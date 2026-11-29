<?php

namespace Tests\Feature;

use App\Filament\Resources\EmployeeResource;
use App\Models\Cuti;
use App\Models\Employee;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\CutiSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Pb02EmployeeAndLeaveTest extends TestCase
{
    use RefreshDatabase;

    private UnitKerja $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->unit = UnitKerja::query()->create([
            'nama' => 'Unit Pengujian PB-02',
        ]);
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    private function createEmployee(string $role = 'pegawai', int $leaveBalance = 12, string $suffix = 'one'): array
    {
        $user = User::query()->create([
            'name' => 'Pegawai ' . $suffix,
            'email' => $suffix . '@example.test',
            'password' => 'password',
            'role' => $role,
            'unit_kerja_id' => $this->unit->getKey(),
        ]);

        $employee = Employee::query()->create([
            'user_id' => $user->getKey(),
            'nama' => 'Pegawai ' . $suffix,
            'email' => $suffix . '@example.test',
            'NIP' => 'PB02-' . strtoupper($suffix),
            'jabatan' => 'Staf Pengujian',
            'unit_kerja_id' => $this->unit->getKey(),
            'tanggal_bergabung' => '2020-01-01',
            'nilai_kinerja' => 80,
            'sisa_cuti_tahunan' => $leaveBalance,
        ]);

        return [$user, $employee];
    }

    private function leavePayload(array $overrides = []): array
    {
        return array_merge([
            'jenis_cuti' => 'Cuti Tahunan',
            'tanggal_cuti_array' => ['2027-01-12', '2027-01-10'],
            'alasan' => 'Keperluan keluarga',
            'alamat_selama_cuti' => 'Yogyakarta',
            'urgensi' => 3,
            'lampiran_link' => null,
        ], $overrides);
    }

    public function test_non_admin_tidak_dapat_mengubah_employee_id_dari_pengajuan_sendiri(): void
    {
        [$user, $employee] = $this->createEmployee('pegawai', 12, 'owner');
        [, $otherEmployee] = $this->createEmployee('pegawai', 12, 'other');

        $prepared = app(CutiSubmissionService::class)->prepare(
            $this->leavePayload(['employee_id' => $otherEmployee->getKey()]),
            $user
        );

        $this->assertSame($employee->getKey(), $prepared['employee_id']);
    }

    public function test_tanggal_dinormalisasi_dan_periode_dihitung_otomatis(): void
    {
        [$user, $employee] = $this->createEmployee();

        $prepared = app(CutiSubmissionService::class)->prepare($this->leavePayload(), $user);

        $this->assertSame($employee->getKey(), $prepared['employee_id']);
        $this->assertSame(['2027-01-10', '2027-01-12'], $prepared['tanggal_cuti_array']);
        $this->assertSame('2027-01-10', $prepared['tanggal_mulai']);
        $this->assertSame('2027-01-12', $prepared['tanggal_akhir']);
        $this->assertSame(2, $prepared['lama_cuti']);
        $this->assertSame('2027-01', $prepared['periode']);
        $this->assertSame(Cuti::STATUS_MENUNGGU_ATASAN, $prepared['status_global']);
    }

    public function test_saldo_cuti_tahunan_yang_tidak_cukup_ditolak(): void
    {
        [$user] = $this->createEmployee('pegawai', 1);

        $this->expectException(ValidationException::class);

        app(CutiSubmissionService::class)->prepare($this->leavePayload(), $user);
    }

    public function test_tanggal_ganda_ditolak(): void
    {
        [$user] = $this->createEmployee();

        $this->expectException(ValidationException::class);

        app(CutiSubmissionService::class)->prepare(
            $this->leavePayload(['tanggal_cuti_array' => ['2027-01-10', '2027-01-10']]),
            $user
        );
    }

    public function test_lampiran_wajib_untuk_cuti_sakit(): void
    {
        [$user] = $this->createEmployee();

        $this->expectException(ValidationException::class);

        app(CutiSubmissionService::class)->prepare(
            $this->leavePayload([
                'jenis_cuti' => 'Cuti Sakit',
                'lampiran_link' => null,
            ]),
            $user
        );
    }

    public function test_lampiran_cuti_sakit_harus_berupa_url_yang_valid(): void
    {
        [$user] = $this->createEmployee();

        $this->expectException(ValidationException::class);

        app(CutiSubmissionService::class)->prepare(
            $this->leavePayload([
                'jenis_cuti' => 'Cuti Sakit',
                'lampiran_link' => 'bukan-url',
            ]),
            $user
        );
    }

    public function test_pengecekan_pengajuan_tidak_mengurangi_saldo_saat_submit(): void
    {
        [$user, $employee] = $this->createEmployee('pegawai', 12);

        app(CutiSubmissionService::class)->prepare($this->leavePayload(), $user);

        $this->assertSame(12, (int) $employee->fresh()->sisa_cuti_tahunan);
    }

    public function test_relasi_pegawai_ke_akun_dan_unit_kerja_tersimpan_benar(): void
    {
        [$user, $employee] = $this->createEmployee();

        $this->assertSame($user->getKey(), $employee->user->getKey());
        $this->assertSame($this->unit->getKey(), $employee->unitKerja->getKey());
        $this->assertSame($employee->getKey(), $user->fresh()->employee->getKey());
    }

    public function test_tanggal_bentrok_dengan_data_lama_berbentuk_rentang_ditolak(): void
    {
        [$user, $employee] = $this->createEmployee();

        Cuti::query()->create([
            'employee_id' => $employee->getKey(),
            'jenis_cuti' => 'Cuti Tahunan',
            'tanggal_mulai' => '2027-01-09',
            'tanggal_akhir' => '2027-01-11',
            'tanggal_cuti_array' => null,
            'alasan' => 'Data lama dengan rentang tanggal',
            'status_global' => Cuti::STATUS_MENUNGGU_ATASAN,
        ]);

        $this->expectException(ValidationException::class);

        app(CutiSubmissionService::class)->prepare(
            $this->leavePayload(['tanggal_cuti_array' => ['2027-01-10']]),
            $user
        );
    }

    public function test_hanya_admin_dan_tata_usaha_yang_dapat_mengelola_data_pegawai(): void
    {
        [$admin] = $this->createEmployee('admin', 12, 'admin');
        [$tu] = $this->createEmployee('tata_usaha', 12, 'tu');
        [$pegawai] = $this->createEmployee('pegawai', 12, 'viewer');

        $this->actingAs($admin)->get(EmployeeResource::getUrl('index'))->assertOk();

        // Setiap autentikasi baru menggunakan session terpisah, sama seperti login pengguna yang berbeda.
        $this->flushSession();
        $this->actingAs($tu)->get(EmployeeResource::getUrl('index'))->assertOk();

        $this->flushSession();
        $this->actingAs($pegawai)->get(EmployeeResource::getUrl('index'))->assertForbidden();
    }
}
