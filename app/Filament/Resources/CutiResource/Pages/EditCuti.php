<?php

namespace App\Filament\Resources\CutiResource\Pages;

use App\Filament\Resources\CutiResource;
use App\Models\Cuti;
use App\Services\CutiSubmissionService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class EditCuti extends EditRecord
{
    protected static string $resource = CutiResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->visible(fn () =>
                    Auth::user()->role === 'admin' ||
                    $this->record->status_global === Cuti::STATUS_MENUNGGU_ATASAN
                ),
        ];
    }

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        $user = Auth::user();

        if ($user->role === 'admin') {
            abort_if(
                ! in_array($this->record->status_global, Cuti::STATUS_PENDING, true),
                403,
                'Data sudah diproses final dan tidak dapat diubah.'
            );

            return;
        }

        abort_if(
            $this->record->status_global !== Cuti::STATUS_MENUNGGU_ATASAN,
            403,
            'Data sudah diproses dan tidak dapat diubah.'
        );

        abort_if(
            ($this->record->employee?->user_id ?? null) !== $user->getKey(),
            403,
            'Anda bukan pemilik pengajuan ini.'
        );
    }

    /**
     * Gunakan baris cuti yang terkunci saat validasi dan update dilakukan.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Cuti {
            $lockedRecord = Cuti::query()
                ->lockForUpdate()
                ->findOrFail($record->getKey());

            // Pemilik pengajuan tidak boleh diganti saat mengedit formulir.
            $data['employee_id'] = $lockedRecord->employee_id;

            $prepared = app(CutiSubmissionService::class)
                ->prepare($data, Auth::user(), $lockedRecord);

            $lockedRecord->update($prepared);

            return $lockedRecord->refresh();
        });
    }
}
