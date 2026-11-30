<?php

namespace App\Filament\Resources\Units\Pages;

use App\Filament\Resources\Units\UnitResource;
use App\Filament\Support\Workspace;
use App\Models\Election;
use App\Models\Unit;
use App\Services\AuditLogger;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

class ManageUnits extends ManageRecords
{
    protected static string $resource = UnitResource::class;

    public function getSubheading(): ?string
    {
        $election = Workspace::managedElection();

        return ($election ? "Milik pemilihan \"{$election->name}\". " : '').'RT dipakai untuk data pemilih, calon Ketua RT, akun Admin RT, dan laptop TPS. Seret baris untuk mengubah urutan.';
    }

    private function election(): Election
    {
        $election = Workspace::managedElection();
        abort_if($election === null, 404);

        return $election;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addUpTo')
                ->label('Tambah banyak RT')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('gray')
                ->visible(fn (): bool => UnitResource::canCreate() && Workspace::managedElection() !== null)
                ->modalHeading('Tambah beberapa RT sekaligus')
                ->modalDescription(fn (): string => 'Sekarang ada '.UnitResource::getEloquentQuery()->count().' RT. RT yang belum ada sampai nomor ini akan dibuat (nama "RT 10", "RT 11", dst.).')
                ->schema([
                    TextInput::make('last')
                        ->label('Sampai RT nomor')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(99)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $election = $this->election();
                    $created = [];

                    foreach (range(1, (int) $data['last']) as $number) {
                        $code = str_pad((string) $number, 2, '0', STR_PAD_LEFT);

                        if ($election->units()->where(fn ($query) => $query->where('code', $code)->orWhere('code', (string) $number))->exists()) {
                            continue;
                        }

                        $unit = $election->units()->create(['code' => $code, 'name' => "RT {$code}", 'sort' => $number]);
                        app(AuditLogger::class)->log('unit.created', $unit, $election, meta: $unit->only(['code', 'name', 'sort']));
                        $created[] = $unit->name;
                    }

                    Notification::make()
                        ->title($created === [] ? 'Tidak ada RT baru; semuanya sudah ada.' : count($created).' RT ditambahkan: '.implode(', ', $created).'.')
                        ->success()
                        ->send();
                }),

            CreateAction::make()
                ->label('Tambah RT')
                ->createAnother(false)
                ->visible(fn (): bool => Workspace::managedElection() !== null)
                ->using(fn (array $data): Model => $this->election()->units()->create($data))
                ->after(fn (Unit $record) => app(AuditLogger::class)->log('unit.created', $record, $record->election, meta: $record->only(['code', 'name', 'sort']))),
        ];
    }
}
