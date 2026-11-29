<?php

namespace App\Filament\Resources\CutiResource\Pages;

use App\Filament\Resources\CutiResource;
use App\Models\Cuti;
use App\Models\Employee;
use App\Models\User;
use App\Services\CutiSubmissionService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CreateCuti extends CreateRecord
{
    protected static string $resource = CutiResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $user = Auth::user();

        if ($user->role !== 'admin') {
            $data['employee_id'] = Employee::query()
                ->where('user_id', $user->getKey())
                ->value('id');
        }

        return $data;
    }

    /**
     * Validasi dan simpan dalam satu transaksi agar pemeriksaan saldo dan
     * bentrok tanggal tidak terpisah dari proses penyimpanan.
     */
    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Cuti {
            $prepared = app(CutiSubmissionService::class)->prepare($data, Auth::user());

            return Cuti::query()->create($prepared);
        });
    }

    protected function afterCreate(): void
    {
        $cuti = $this->record;
        $unitKerja = $cuti->employee?->unitKerja;
        $lamaCuti = $cuti->lama_cuti;
        $isSelfSubmission = $unitKerja && $unitKerja->ketua_user_id === Auth::id();

        if ($unitKerja && $unitKerja->ketua_user_id && ! $isSelfSubmission) {
            $ketuaTim = User::query()->find($unitKerja->ketua_user_id);

            if ($ketuaTim) {
                Notification::make()
                    ->title('Pengajuan Cuti Baru')
                    ->body('Pegawai ' . ($cuti->employee?->nama ?? '-') . " mengajukan cuti selama {$lamaCuti} hari. Mohon diperiksa.")
                    ->icon('heroicon-o-document-text')
                    ->warning()
                    ->actions([
                        \Filament\Notifications\Actions\Action::make('Lihat')
                            ->url(CutiResource::getUrl('index')),
                    ])
                    ->sendToDatabase($ketuaTim);
            }
        }

        // Pengajuan ketua unit sendiri atau unit tanpa ketua diteruskan ke TU.
        if ($isSelfSubmission || ! $unitKerja?->ketua_user_id) {
            $penerima = User::query()->where('role', 'tata_usaha')->get();

            if ($penerima->isNotEmpty()) {
                Notification::make()
                    ->title('Pengajuan Cuti Baru (Via Tata Usaha)')
                    ->body($isSelfSubmission
                        ? 'Pengajuan cuti oleh Ketua Unit ' . ($cuti->employee?->nama ?? '-') . " selama {$lamaCuti} hari. Diteruskan langsung ke Tata Usaha."
                        : 'Pengajuan cuti ' . ($cuti->employee?->nama ?? '-') . " selama {$lamaCuti} hari. Unit ini belum memiliki ketua, mohon diproses Tata Usaha.")
                    ->icon('heroicon-o-document-text')
                    ->warning()
                    ->actions([
                        \Filament\Notifications\Actions\Action::make('Lihat')
                            ->url(CutiResource::getUrl('index')),
                    ])
                    ->sendToDatabase($penerima);
            }
        }
    }
}
