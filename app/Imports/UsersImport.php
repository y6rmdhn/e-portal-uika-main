<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Models\Jabatan;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserJabatanUnit;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\SkipsOnError;
use Maatwebsite\Excel\Concerns\SkipsErrors;

class UsersImport implements ToCollection, WithHeadingRow, SkipsOnError
{
    use SkipsErrors;

    public array $imported = [];
    public array $failed   = [];

    private array $jabatanMap = [
        'Mahasiswa'  => 102,
        'Dosen'      => 21,
        'Dosen_Ext'  => 21,
        // Pegawai tidak ada di sini — harus dari kolom Jabatan di CSV
    ];

    private array $roleMap = [
        'mahasiswa' => 'Mahasiswa',
        'dosen'     => 'Dosen',
        'admin'     => 'Admin',
        'pegawai'   => 'Pegawai',
        'dosen_ext' => 'Dosen_Ext',
    ];

    private function findJabatan(string $namaJabatan): ?Jabatan
    {
        $input = strtolower(trim($namaJabatan));

        // 1. Exact match
        $jabatan = Jabatan::whereRaw("LOWER(nama_jabatan) = ?", [$input])->first();
        if ($jabatan) return $jabatan;

        // 2. LIKE match
        $jabatan = Jabatan::whereRaw("LOWER(nama_jabatan) LIKE ?", ['%' . $input . '%'])->first();
        if ($jabatan) return $jabatan;

        // 3. Normalize double huruf (staff -> staf)
        $normalized = preg_replace('/(.)\1+/', '$1', $input);
        $jabatan = Jabatan::whereRaw("LOWER(nama_jabatan) LIKE ?", ['%' . $normalized . '%'])->first();
        if ($jabatan) return $jabatan;

        // 4. Keyword match tiap kata
        $keywords = explode(' ', $normalized);
        foreach ($keywords as $keyword) {
            if (strlen($keyword) > 2) {
                $jabatan = Jabatan::whereRaw(
                    "LOWER(nama_jabatan) LIKE ?",
                    ['%' . $keyword . '%']
                )->first();
                if ($jabatan) return $jabatan;
            }
        }

        return null;
    }

    /**
     * Hitung jabatan_id + model Jabatan berdasarkan role & kolom jabatan CSV.
     * Dipakai bareng-bareng oleh flow insert baru maupun restore soft-deleted user.
     */
    private function resolveJabatan(string $role, ?string $jabatan): array
    {
        $jabatanId    = null;
        $jabatanModel = null;

        if ($role === 'Pegawai' && $jabatan) {
            $jabatanModel = $this->findJabatan($jabatan);
            if ($jabatanModel) {
                $jabatanId = $jabatanModel->id;
            }
            // Jabatan diisi di file tapi tidak ketemu di master: jabatanId
            // tetap null, supaya tetap ter-log sebagai perlu dicek manual
            // (lihat pemanggil resolveJabatan()) — tidak di-fallback ke
            // jabatan generik supaya kesalahan ketik tidak tersembunyi.
        } elseif ($role === 'Pegawai') {
            // Pegawai tanpa kolom jabatan di file sama sekali: beri jabatan
            // generik "Pegawai" (dibuat sekali, idempotent) supaya tidak
            // tampil "Tidak Ada Jabatan" di admin panel. Permission-nya
            // kosong sampai di-set manual lewat menu Roles & Permissions.
            $jabatanModel = Jabatan::firstOrCreate(
                ['name' => 'Pegawai'],
                ['nama_jabatan' => 'Pegawai', 'guard_name' => 'web']
            );
            $jabatanId = $jabatanModel->id;
        } else {
            $jabatanId = $this->jabatanMap[$role] ?? null;
            if ($jabatanId) {
                $jabatanModel = Jabatan::find($jabatanId);
            }
        }

        return [$jabatanId, $jabatanModel];
    }

    /**
     * Assign role Spatie ke user + update role_id di tb_users.
     */
    private function applyJabatan(string $userId, string $email, ?int $jabatanId, ?Jabatan $jabatanModel): void
    {
        if (!$jabatanId || !$jabatanModel) {
            return;
        }

        $userModel = User::where('user_id', $userId)->first();

        if ($userModel) {
            try {
                $userModel->assignRole($jabatanModel->name);
            } catch (\Exception $e) {
                \Log::warning("Import: assign role gagal untuk {$email}: " . $e->getMessage());
            }
        }

        DB::connection('pgsql')
            ->table('tb_users')
            ->where('user_id', $userId)
            ->update(['role_id' => $jabatanId]);
    }

    public function collection(Collection $rows): void
    {
        foreach ($rows as $row) {
            try {
                // Setiap baris dibungkus transaksi/savepoint sendiri, supaya
                // kalau satu baris gagal (error SQL asli), baris lain tidak
                // ikut ter-abort (Postgres mengabort seluruh transaksi kalau
                // ada query gagal, dan Excel::import() membungkus semua baris
                // dalam satu transaksi besar di koneksi default).
                DB::connection('pgsql')->transaction(function () use ($row) {
                    $this->processRow($row);
                });
            } catch (\Exception $e) {
                $this->failed[] = [
                    'email'  => $row['email'] ?? '?',
                    'reason' => $e->getMessage(),
                ];
            }
        }
    }

    private function processRow(Collection $row): void
    {
        // Skip baris kosong - kalau email kosong langsung skip
        if (empty(trim($row['email'] ?? ''))) {
            return;
        }

        // Validasi email
        if (!filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            $this->failed[] = [
                'email'  => $row['email'],
                'reason' => 'Format email tidak valid.',
            ];
            return;
        }

        // -- Validasi & normalisasi role (case-insensitive, trim) --
        $roleInput = strtolower(trim($row['role'] ?? ''));

        if (!isset($this->roleMap[$roleInput])) {
            $this->failed[] = [
                'email'  => $row['email'],
                'reason' => "Role '{$row['role']}' tidak dikenali. Gunakan: Mahasiswa, Dosen, Admin, Pegawai, atau Dosen_Ext.",
            ];
            return;
        }

        $role     = $this->roleMap[$roleInput];
        $nidn     = (!empty($row['nidn']) && $row['nidn'] !== '-') ? trim($row['nidn']) : null;
        $npm      = (!empty($row['npm'])  && $row['npm']  !== '-') ? trim($row['npm'])  : null;
        $nama     = !empty($row['nama'])     ? trim($row['nama'])     : null;
        $nip      = trim((string) ($row['nip'] ?? ''));
        $nip      = $nip !== '' ? mb_substr($nip, 0, 30) : null;
        $noHp     = trim((string) ($row['no_hp'] ?? $row['telepon'] ?? $row['no_telp'] ?? $row['phone'] ?? ''));
        $noHp     = $noHp !== '' ? mb_substr($noHp, 0, 50) : null;
        $password = !empty($row['password']) ? trim($row['password']) : 'password123';
        $jabatan  = !empty($row['jabatan'])  ? trim($row['jabatan'])  : null;
        $unit     = !empty($row['unit'])     ? trim($row['unit'])     : null;

        // Cek email sudah ada
        $existing = DB::connection('pgsql')
            ->table('tb_users')
            ->where('email', $row['email'])
            ->first();

        if ($existing) {
            if ($existing->deleted_at !== null) {
                // -- Restore soft-deleted user --
                [$jabatanId, $jabatanModel] = $this->resolveJabatan($role, $jabatan);

                if (!$jabatanModel && $role === 'Pegawai' && $jabatan) {
                    \Log::warning("Import (restore): jabatan '{$jabatan}' tidak ditemukan untuk {$row['email']}");
                }

                DB::connection('pgsql')->table('tb_users')
                    ->where('email', $row['email'])
                    ->update([
                        'role'       => $role,
                        'nidn'       => $nidn,
                        'npm'        => $npm,
                        'role_id'    => $jabatanId,
                        'deleted_at' => null,
                        'updated_at' => now(),
                    ]);

                $this->applyJabatan($existing->user_id, $row['email'], $jabatanId, $jabatanModel);

                // -- Auto-assign unit (restore) --
                if ($unit) {
                    $unitModel = Unit::where('code', $unit)->first();

                    if (!$unitModel) {
                        $unitModel = Unit::whereRaw(
                            "LOWER(nama_unit) LIKE ?",
                            ['%' . strtolower($unit) . '%']
                        )->first();
                    }

                    if ($unitModel && $jabatanId) {
                        UserJabatanUnit::firstOrCreate([
                            'user_id'    => $existing->user_id,
                            'jabatan_id' => $jabatanId,
                            'unit_id'    => $unitModel->id,
                        ]);

                        DB::connection('pgsql')
                            ->table('tb_users')
                            ->where('user_id', $existing->user_id)
                            ->update(['department_code' => $unitModel->code]);
                    }
                }

                $this->imported[] = $row['email'];
            } else {
                $this->failed[] = [
                    'email'  => $row['email'],
                    'reason' => 'Email sudah terdaftar.',
                ];
            }
            return;
        }

        // Cek NIDN duplikat
        if ($nidn) {
            $nidnExists = DB::connection('pgsql')
                ->table('tb_users')
                ->whereRaw("TRIM(nidn) = ?", [$nidn])
                ->whereNull('deleted_at')
                ->exists();

            if ($nidnExists) {
                $this->failed[] = [
                    'email'  => $row['email'],
                    'reason' => "NIDN {$nidn} sudah terdaftar di sistem.",
                ];
                return;
            }
        }

        // Cek NPM duplikat
        if ($npm) {
            $npmExists = DB::connection('pgsql')
                ->table('tb_users')
                ->whereRaw("TRIM(npm) = ?", [$npm])
                ->whereNull('deleted_at')
                ->exists();

            if ($npmExists) {
                $this->failed[] = [
                    'email'  => $row['email'],
                    'reason' => "NPM {$npm} sudah terdaftar di sistem.",
                ];
                return;
            }
        }

        // Cek NIP duplikat
        if ($nip) {
            $nipExists = DB::connection('pgsql')->table('tb_data_pribadi as dp')
                ->join('tb_users as u', 'u.user_id', '=', 'dp.user_id')
                ->whereRaw('TRIM(dp.nip) = ?', [$nip])
                ->whereNull('u.deleted_at')
                ->exists();

            if ($nipExists) {
                $this->failed[] = [
                    'email'  => $row['email'],
                    'reason' => "NIP {$nip} sudah terdaftar di sistem.",
                ];
                return;
            }
        }

        $userId = Str::uuid()->toString();

        // Insert ke tb_users pgsql
        DB::connection('pgsql')->table('tb_users')->insert([
            'user_id'    => $userId,
            'email'      => $row['email'],
            'password'   => Hash::make($password),
            'role'       => $role,
            'nidn'       => $nidn,
            'npm'        => $npm,
            'isverified' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Insert ke tb_data_pribadi
        DB::connection('pgsql')->table('tb_data_pribadi')->insert([
            'dp_id'        => Str::uuid()->toString(),
            'user_id'      => $userId,
            'nama_lengkap' => $nama,
            'email'        => $row['email'],
            'no_hp'        => $noHp,
            'nip'          => $nip,
        ]);

        // -- Auto-assign jabatan --
        [$jabatanId, $jabatanModel] = $this->resolveJabatan($role, $jabatan);

        if (!$jabatanModel && $role === 'Pegawai' && $jabatan) {
            \Log::warning("Import: jabatan '{$jabatan}' tidak ditemukan untuk {$row['email']}");
        }

        $this->applyJabatan($userId, $row['email'], $jabatanId, $jabatanModel);

        // -- Auto-assign unit --
        if ($unit) {
            $unitModel = Unit::where('code', $unit)->first();

            if (!$unitModel) {
                $unitModel = Unit::whereRaw(
                    "LOWER(nama_unit) LIKE ?",
                    ['%' . strtolower($unit) . '%']
                )->first();
            }

            if ($unitModel && $jabatanId) {
                UserJabatanUnit::firstOrCreate([
                    'user_id'    => $userId,
                    'jabatan_id' => $jabatanId,
                    'unit_id'    => $unitModel->id,
                ]);

                DB::connection('pgsql')
                    ->table('tb_users')
                    ->where('user_id', $userId)
                    ->update(['department_code' => $unitModel->code]);
            }
        }

        $this->imported[] = $row['email'];
    }

    public function rules(): array
    {
        return [];
    }
}
