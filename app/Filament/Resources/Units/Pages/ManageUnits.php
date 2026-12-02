<?php

namespace App\Filament\Resources\Units\Pages;

use App\Enums\ElectionMode;
use App\Filament\Resources\Units\UnitResource;
use App\Filament\Support\Workspace;
use App\Models\Election;
use App\Models\Unit;
use App\Services\AuditLogger;
use App\Services\Voting\ElectionCopier;
use App\Services\Voting\VotingException;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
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

        return ($election ? "Milik pemilihan \"{$election->name}\". " : '').Workspace::groupLabel().' dipakai untuk data pemilih, calon, akun petugas meja, dan laptop bilik. Seret baris untuk mengubah urutan.';
    }

    private function election(): Election
    {
        $election = Workspace::managedElection();
        abort_if($election === null, 404);

        return $election;
    }

    /**
     * Pemilihan Resmi lain yang punya RT/kelompok untuk disalin.
     *
     * @return array<int, string>
     */
    private function copySources(): array
    {
        $current = Workspace::managedElection();

        return Election::query()
            ->where('mode', ElectionMode::Resmi)
            ->whereKeyNot($current?->id ?? 0)
            ->whereHas('units')
            ->latest('id')
            ->pluck('name', 'id')
            ->all();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('copyFromElection')
                ->label('Salin dari pemilihan lain')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->visible(fn (): bool => (auth()->user()?->isSuperAdmin() ?? false)
                    && (Workspace::managedElection()?->status->allowsConfigurationChanges() ?? false)
                    && $this->copySources() !== [])
                ->modalHeading('Salin dari pemilihan lain')
                ->modalDescription('Daftar RT/kelompok dan kolom data pemilih disalin ke pemilihan ini. RT yang kodenya sudah ada tidak dibuat dobel.')
                ->modalSubmitActionLabel('Salin')
                ->schema([
                    Select::make('source')
                        ->label('Salin dari')
                        ->options(fn (): array => $this->copySources())
                        ->required(),
                    Toggle::make('with_voters')
                        ->label('Salin juga data pemilihnya')
                        ->helperText('Pemilih yang NIK-nya (atau nama + tanggal lahir) sudah ada di pemilihan ini dilewati.'),
                    Toggle::make('move_accounts')
                        ->label('Pindahkan akun Admin RT ke pemilihan ini')
                        ->helperText('Akun Admin RT pemilihan sumber langsung bekerja di RT yang sama pada pemilihan ini.'),
                ])
                ->action(function (array $data, Action $action): void {
                    $source = Election::query()->findOrFail($data['source']);

                    try {
                        $counts = app(ElectionCopier::class)->copy($source, $this->election(), auth()->user(), (bool) ($data['with_voters'] ?? false), (bool) ($data['move_accounts'] ?? false));
                    } catch (VotingException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();

                        return;
                    }

                    Notification::make()
                        ->title("Disalin dari \"{$source->name}\".")
                        ->body("{$counts['units']} RT/kelompok, {$counts['fields']} kolom, {$counts['voters']} pemilih, {$counts['accounts']} akun dipindah.")
                        ->success()
                        ->send();
                }),

            Action::make('addUpTo')
                ->label(fn (): string => 'Tambah banyak '.Workspace::groupLabel())
                ->icon(Heroicon::OutlinedPlusCircle)
                ->color('gray')
                ->visible(fn (): bool => UnitResource::canCreate() && Workspace::managedElection() !== null)
                ->modalHeading('Tambah beberapa RT sekaligus')
                ->modalDescription(fn (): string => 'Sekarang ada '.UnitResource::getEloquentQuery()->count().' '.Workspace::groupLabel().'. Yang belum ada sampai nomor ini akan dibuat (nama "'.Workspace::groupLabel().' 10", "'.Workspace::groupLabel().' 11", dst.).')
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

                        $unit = $election->units()->create(['code' => $code, 'name' => $election->groupLabel()." {$code}", 'sort' => $number]);
                        app(AuditLogger::class)->log('unit.created', $unit, $election, meta: $unit->only(['code', 'name', 'sort']));
                        $created[] = $unit->name;
                    }

                    Notification::make()
                        ->title($created === [] ? 'Tidak ada RT baru; semuanya sudah ada.' : count($created).' RT ditambahkan: '.implode(', ', $created).'.')
                        ->success()
                        ->send();
                }),

            CreateAction::make()
                ->label(fn (): string => 'Tambah '.Workspace::groupLabel())
                ->createAnother(false)
                ->visible(fn (): bool => Workspace::managedElection() !== null)
                ->using(fn (array $data): Model => $this->election()->units()->create($data))
                ->after(fn (Unit $record) => app(AuditLogger::class)->log('unit.created', $record, $record->election, meta: $record->only(['code', 'name', 'sort']))),
        ];
    }
}
