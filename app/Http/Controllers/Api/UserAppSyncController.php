<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tombol "Sinkronkan ke aplikasi lain" di manajemen user E-Portal.
 *
 * Untuk setiap user terpilih dan setiap aplikasi tujuan (UCL, SIAKAD, SIMPEG, CBT):
 *   - sudah ada di aplikasi tujuan  -> diabaikan  (status "exists")
 *   - belum ada                     -> dibuat      (status "created")
 *   - gagal / tidak terjangkau      -> "failed" + alasan singkat
 *   - aplikasi belum dikonfigurasi  -> "skipped"
 *
 * Password TIDAK pernah dikirim. Akun baru di aplikasi tujuan hanya bisa dipakai
 * lewat SSO E-Portal. Komunikasi server-ke-server memakai header X-Provision-Key
 * (env SSO_PROVISION_KEY), terpisah dari kunci logout.
 */
class UserAppSyncController extends Controller
{
    private const CHUNK = 50;

    public function __construct(protected ActivityLogService $activityLog) {}

    /** Daftar aplikasi tujuan beserta status konfigurasinya (untuk UI). */
    public function targets(): JsonResponse
    {
        $out = [];
        foreach ($this->targetMap() as $key => $t) {
            $out[] = ['key' => $key, 'label' => $t['label'], 'configured' => (bool) $t['url']];
        }
        return response()->json(['status' => 200, 'data' => $out]);
    }

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_ids'   => ['required', 'array', 'min:1', 'max:200'],
            'user_ids.*' => ['required', 'string', 'max:64'],
            'apps'       => ['sometimes', 'array', 'min:1'],
            'apps.*'     => ['string', 'in:ucl,siakad,simpeg,cbt'],
        ]);

        $targets = $this->targetMap();
        $apps = $data['apps'] ?? array_keys($targets);

        $users = User::with('dataPribadi')
            ->whereIn('user_id', $data['user_ids'])
            ->get()
            ->keyBy('user_id');

        $payloads = [];
        foreach ($users as $u) {
            $payloads[$u->user_id] = [
                'user_id'         => (string) $u->user_id,
                'email'           => trim((string) $u->email),
                'npm'             => trim((string) $u->npm) ?: null,
                'nidn'            => trim((string) $u->nidn) ?: null,
                'nip'             => trim((string) ($u->dataPribadi->nip ?? '')) ?: null,
                'nama_lengkap'    => trim((string) ($u->dataPribadi->nama_lengkap ?? '')) ?: null,
                'role'            => (string) $u->role,
                'isverified'      => (bool) $u->isverified,
                'department_code' => $u->department_code,
            ];
        }

        // results[user_id][app] = ['status' => ..., 'message' => ...]
        $results = [];
        foreach ($data['user_ids'] as $id) {
            $results[$id] = [];
            if (!isset($payloads[$id])) {
                foreach ($apps as $app) {
                    $results[$id][$app] = ['status' => 'failed', 'message' => 'User tidak ditemukan di E-Portal'];
                }
            }
        }

        foreach ($apps as $app) {
            $t = $targets[$app];
            $ids = array_keys($payloads);

            if (!$t['url'] || !config('services.sso.provision_key')) {
                foreach ($ids as $id) {
                    $results[$id][$app] = ['status' => 'skipped', 'message' => 'Aplikasi belum dikonfigurasi'];
                }
                continue;
            }

            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $batch = array_map(fn ($id) => $payloads[$id], $chunk);
                $byUser = $this->callApp($t['url'], $batch);

                foreach ($chunk as $id) {
                    $results[$id][$app] = $byUser[$id] ?? ['status' => 'failed', 'message' => 'Tidak ada respons'];
                }
            }
        }

        // Ringkasan per aplikasi
        $summary = [];
        foreach ($apps as $app) {
            $summary[$app] = ['exists' => 0, 'created' => 0, 'failed' => 0, 'skipped' => 0];
            foreach ($results as $perUser) {
                $st = $perUser[$app]['status'] ?? 'failed';
                $summary[$app][$st] = ($summary[$app][$st] ?? 0) + 1;
            }
        }

        $rows = [];
        foreach ($data['user_ids'] as $id) {
            $u = $payloads[$id] ?? null;
            $rows[] = [
                'user_id' => $id,
                'email'   => $u['email'] ?? null,
                'nama'    => $u['nama_lengkap'] ?? null,
                'apps'    => $results[$id],
            ];
        }

        $this->activityLog->logForCurrentUser(
            'user_sync_apps',
            'Sinkronisasi ' . count($data['user_ids']) . ' user ke ' . implode(', ', $apps),
            ['summary' => $summary]
        );

        return response()->json([
            'status'  => 200,
            'message' => 'Sinkronisasi selesai.',
            'data'    => ['summary' => $summary, 'results' => $rows],
        ]);
    }

    /** @return array<string,array{label:string,url:?string}> */
    private function targetMap(): array
    {
        $join = fn (?string $base, string $path) => $base ? rtrim($base, '/') . $path : null;

        return [
            'ucl'     => ['label' => 'UCL',    'url' => $join(env('UCL_URL'), '/sso/provision')],
            'siakad'  => ['label' => 'SIAKAD', 'url' => $join(config('services.siakad.url'), '/api/sso/provision')],
            'simpeg'  => ['label' => 'SIMPEG', 'url' => $join(config('services.simpeg.url'), '/api/sso/provision')],
            // CBT hanya membuat akun dosen & mahasiswa; role lain dijawab "skipped".
            'cbt'     => ['label' => 'CBT',    'url' => $join(env('CBT_URL'), '/api/sso/provision')],
        ];
    }

    /** @return array<string,array{status:string,message:?string}> hasil per user_id */
    private function callApp(string $url, array $batch): array
    {
        try {
            $res = Http::timeout(60)
                ->withHeaders(['X-Provision-Key' => config('services.sso.provision_key')])
                ->acceptJson()
                ->post($url, ['users' => $batch]);
        } catch (\Throwable $e) {
            Log::warning("Sync user ke {$url} gagal: " . $e->getMessage());
            return $this->failAll($batch, 'Aplikasi tidak terjangkau');
        }

        if (!$res instanceof HttpResponse || !$res->successful()) {
            $code = $res instanceof HttpResponse ? $res->status() : 0;
            Log::warning("Sync user ke {$url} HTTP {$code}");
            $msg = $code === 404 ? 'Endpoint sinkron belum tersedia di aplikasi tujuan'
                 : ($code === 401 ? 'Kunci sinkron ditolak aplikasi tujuan' : "Aplikasi tujuan menjawab HTTP {$code}");
            return $this->failAll($batch, $msg);
        }

        $out = [];
        foreach ((array) $res->json('results', []) as $r) {
            $id = (string) ($r['user_id'] ?? '');
            $st = $r['result'] ?? 'failed';
            if (!in_array($st, ['exists', 'created', 'failed', 'skipped'], true)) {
                $st = 'failed';
            }
            $out[$id] = ['status' => $st, 'message' => $r['message'] ?? null];
        }
        return $out;
    }

    private function failAll(array $batch, string $message): array
    {
        $out = [];
        foreach ($batch as $u) {
            $out[$u['user_id']] = ['status' => 'failed', 'message' => $message];
        }
        return $out;
    }
}
