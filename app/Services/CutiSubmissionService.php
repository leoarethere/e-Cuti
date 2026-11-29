<?php

namespace App\Services;

use App\Models\Cuti;
use App\Models\Employee;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CutiSubmissionService
{
    private const JENIS_CUTI = [
        'Cuti Tahunan',
        'Cuti Besar',
        'Cuti Sakit',
        'Cuti Melahirkan',
        'Cuti Alasan Penting',
        'Cuti Luar Tanggungan',
        'Cuti Tugas',
        'Cuti Belajar',
        'Izin Lainnya',
    ];

    /**
     * Validasi dan normalisasi data pengajuan cuti.
     *
     * Pemanggil sebaiknya menjalankan method ini di dalam DB::transaction()
     * agar lock pada baris pegawai melindungi pemeriksaan saldo dan bentrok
     * tanggal dari dua pengajuan bersamaan.
     *
     * @throws ValidationException
     */
    public function prepare(array $data, User $user, ?Cuti $existing = null): array
    {
        // Akun non-admin hanya boleh mengajukan cuti atas profilnya sendiri.
        $employeeId = $user->role === 'admin'
            ? ($data['employee_id'] ?? null)
            : $user->employee?->getKey();

        if (! $employeeId) {
            throw ValidationException::withMessages([
                'employee_id' => 'Akun Anda belum terhubung dengan data pegawai. Hubungi administrator.',
            ]);
        }

        /** @var Employee|null $employee */
        $employee = Employee::query()
            ->lockForUpdate()
            ->find($employeeId);

        if (! $employee) {
            throw ValidationException::withMessages([
                'employee_id' => 'Data pegawai yang dipilih tidak ditemukan atau sudah tidak aktif.',
            ]);
        }

        // Text input kosong dinormalisasi menjadi null sebelum validasi URL.
        if (($data['lampiran_link'] ?? null) === '') {
            $data['lampiran_link'] = null;
        }

        $rules = [
            'jenis_cuti' => ['required', 'string', Rule::in(self::JENIS_CUTI)],
            'tanggal_cuti_array' => ['required', 'array', 'min:1'],
            'tanggal_cuti_array.*' => ['required', 'string', 'date_format:Y-m-d', 'distinct'],
            'alasan' => ['required', 'string', 'max:5000'],
            'alamat_selama_cuti' => ['required', 'string', 'max:5000'],
            'urgensi' => ['required', 'integer', 'between:1,5'],
            'lampiran_link' => ['nullable', 'url', 'max:255'],
        ];

        if (($data['jenis_cuti'] ?? null) === 'Cuti Sakit') {
            $rules['lampiran_link'] = ['required', 'url', 'max:255'];
        }

        if ($existing && $user->role === 'admin' && array_key_exists('status_global', $data)) {
            $rules['status_global'] = [
                'nullable',
                Rule::in([
                    Cuti::STATUS_MENUNGGU_ATASAN,
                    Cuti::STATUS_MENUNGGU_TU,
                    Cuti::STATUS_MENUNGGU_KEPALA,
                    Cuti::STATUS_DISETUJUI,
                ]),
            ];
        }

        Validator::make($data, $rules, [
            'tanggal_cuti_array.required' => 'Pilih minimal satu tanggal cuti.',
            'tanggal_cuti_array.min' => 'Pilih minimal satu tanggal cuti.',
            'tanggal_cuti_array.*.date_format' => 'Setiap tanggal harus menggunakan format YYYY-MM-DD.',
            'tanggal_cuti_array.*.distinct' => 'Tanggal yang sama tidak boleh dipilih lebih dari satu kali.',
            'lampiran_link.required' => 'Lampiran berupa tautan dokumen wajib diisi untuk Cuti Sakit.',
            'lampiran_link.url' => 'Lampiran harus berupa URL yang valid.',
        ])->validate();

        $dates = collect($data['tanggal_cuti_array'])
            ->map(fn (string $date): string => Carbon::createFromFormat('!Y-m-d', $date)->format('Y-m-d'))
            ->sort()
            ->values()
            ->all();

        if (in_array($user->role, ['pegawai', 'ketua_tim'], true)) {
            $containsPastDate = collect($dates)
                ->contains(fn (string $date): bool => Carbon::parse($date)->lt(now()->startOfDay()));

            if ($containsPastDate) {
                throw ValidationException::withMessages([
                    'tanggal_cuti_array' => 'Pengajuan cuti untuk tanggal lampau tidak diizinkan bagi Pegawai dan Ketua Unit.',
                ]);
            }
        }

        $leaveDays = count($dates);

        if ($data['jenis_cuti'] === 'Cuti Tahunan' && $employee->sisa_cuti_tahunan < $leaveDays) {
            throw ValidationException::withMessages([
                'tanggal_cuti_array' => sprintf(
                    'Sisa cuti tahunan tidak mencukupi. Pengajuan %d hari, sedangkan saldo tersedia %d hari.',
                    $leaveDays,
                    $employee->sisa_cuti_tahunan
                ),
            ]);
        }

        if ($this->hasDateConflict($employee, $dates, $existing)) {
            throw ValidationException::withMessages([
                'tanggal_cuti_array' => 'Tanggal yang dipilih berbenturan dengan pengajuan cuti lain yang masih menunggu atau telah disetujui.',
            ]);
        }

        $data['employee_id'] = $employee->getKey();
        $data['tanggal_cuti_array'] = $dates;
        $data['tanggal_mulai'] = $dates[0];
        $data['tanggal_akhir'] = $dates[array_key_last($dates)];
        $data['lama_cuti'] = $leaveDays;
        $data['periode'] = Carbon::parse($dates[0])->format('Y-m');

        // Status persetujuan hanya dibuat oleh server, bukan dari payload form.
        unset(
            $data['status_atasan_langsung'],
            $data['status_tata_usaha'],
            $data['status_kepala'],
            $data['atasan_langsung_approver_id'],
            $data['tata_usaha_approver_id'],
            $data['kepala_stasiun_approver_id']
        );

        if ($existing) {
            if ($user->role !== 'admin') {
                unset($data['status_global']);
            }

            return $data;
        }

        $data['status_atasan_langsung'] = 'pending';
        $data['status_tata_usaha'] = 'pending';
        $data['status_kepala'] = 'pending';
        $data['status_global'] = Cuti::STATUS_MENUNGGU_ATASAN;

        // Ketua Unit tidak boleh memutuskan pengajuan cutinya sendiri.
        if ($employee->unitKerja?->ketua_user_id === $user->getKey()) {
            $data['status_atasan_langsung'] = 'approved';
            $data['status_global'] = Cuti::STATUS_MENUNGGU_TU;
        }

        return $data;
    }

    private function hasDateConflict(Employee $employee, array $dates, ?Cuti $existing): bool
    {
        $query = Cuti::query()
            ->where('employee_id', $employee->getKey())
            ->whereIn('status_global', Cuti::STATUS_PENDING_OR_APPROVED);

        if ($existing) {
            $query->whereKeyNot($existing->getKey());
        }

        return $query
            ->where(function ($dateQuery) use ($dates): void {
                // Format JSON disimpan sebagai array string tanggal ISO.
                $dateQuery->where(function ($jsonQuery) use ($dates): void {
                    foreach ($dates as $date) {
                        $jsonQuery->orWhere('tanggal_cuti_array', 'like', '%"' . $date . '"%');
                    }
                });

                // Dukungan untuk data lama yang hanya menyimpan tanggal_mulai/tanggal_akhir.
                $dateQuery->orWhere(function ($legacyQuery) use ($dates): void {
                    $legacyQuery
                        ->where(function ($emptyArrayQuery): void {
                            $emptyArrayQuery
                                ->whereNull('tanggal_cuti_array')
                                ->orWhere('tanggal_cuti_array', '[]');
                        })
                        ->where(function ($rangeQuery) use ($dates): void {
                            foreach ($dates as $date) {
                                $rangeQuery->orWhere(function ($dayQuery) use ($date): void {
                                    $dayQuery
                                        ->whereDate('tanggal_mulai', '<=', $date)
                                        ->whereDate('tanggal_akhir', '>=', $date);
                                });
                            }
                        });
                });
            })
            ->exists();
    }
}
