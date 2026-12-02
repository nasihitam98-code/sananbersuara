<?php

namespace App\Filament\Resources\VoterFields\Pages;

use App\Filament\Resources\VoterFields\VoterFieldResource;
use App\Filament\Support\Workspace;
use App\Services\Voters\VoterFieldManager;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Database\Eloquent\Model;

class ManageVoterFields extends ManageRecords
{
    protected static string $resource = VoterFieldResource::class;

    public function getSubheading(): ?string
    {
        return 'Nama dan '.Workspace::groupLabel().' selalu ada. Sesuaikan kolom lain dengan kebutuhan (mis. kampus: NIM, angkatan, program studi). Seret baris untuk mengubah urutan.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Tambah kolom')
                ->createAnother(false)
                ->visible(fn (): bool => Workspace::managedElection() !== null)
                ->using(fn (array $data): Model => app(VoterFieldManager::class)->create(Workspace::managedElection(), $data, auth()->user())),
        ];
    }
}
