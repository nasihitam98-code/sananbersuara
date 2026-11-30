<?php

namespace App\Filament\Resources\VoterFields;

use App\Enums\ElectionMode;
use App\Enums\VoterFieldType;
use App\Filament\Resources\VoterFields\Pages\ManageVoterFields;
use App\Filament\Support\Workspace;
use App\Models\VoterField;
use App\Services\AuditLogger;
use App\Services\Voters\VoterFieldManager;
use App\Services\Voting\VotingException;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Kolom data pemilih (Super Admin): sesuaikan isian pemilih untuk RT, kampus, atau organisasi. Nama dan RT selalu ada;
 * kolom bawaan bisa dimatikan/diganti namanya, kolom tambahan (mis. NIM, angkatan) bisa ditambah, diubah, dan dihapus.
 */
class VoterFieldResource extends Resource
{
    protected static ?string $model = VoterField::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Persiapan';

    protected static ?int $navigationSort = 5;

    protected static ?string $modelLabel = 'kolom';

    protected static ?string $pluralModelLabel = 'Kolom Data Pemilih';

    protected static ?string $slug = 'kolom-pemilih';

    public static function shouldRegisterNavigation(): bool
    {
        return Workspace::showsInElection(ElectionMode::Resmi) && parent::shouldRegisterNavigation();
    }

    /**
     * Hanya kolom milik pemilihan yang sedang diatur.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('election_id', Workspace::managedElection()?->id ?? 0);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('label')
                    ->label('Nama kolom')
                    ->helperText('Tampil di form, tabel, Meja Izin, dan menjadi judul kolom di template Excel.')
                    ->required()
                    ->maxLength(120),
                Select::make('type')
                    ->label('Jenis isian')
                    ->options(VoterFieldType::class)
                    ->default(VoterFieldType::Text)
                    ->required()
                    ->live()
                    ->disabledOn('edit')
                    ->helperText(fn (string $operation): ?string => $operation === 'edit' ? 'Jenis tidak bisa diubah setelah dibuat (data lama bisa tidak cocok). Hapus lalu buat lagi bila perlu.' : null)
                    ->hidden(fn (?VoterField $record): bool => $record?->is_builtin === true),
                TagsInput::make('options')
                    ->label('Daftar pilihan')
                    ->placeholder('Ketik lalu Enter, mis. 2023')
                    ->helperText('Pemilih hanya bisa diisi salah satu pilihan ini.')
                    ->columnSpanFull()
                    ->required(fn (Get $get, ?VoterField $record): bool => static::isSelect($get, $record))
                    ->visible(fn (Get $get, ?VoterField $record): bool => static::isSelect($get, $record)),
                Toggle::make('is_required')->label('Wajib diisi')->helperText('Ditanyakan juga di form Buat dan Tambah darurat.'),
                Toggle::make('show_on_desk')->label('Tampil di Meja Izin')->helperText('Membantu petugas memastikan orangnya, mis. NIM.'),
                Toggle::make('is_active')->label('Aktif')->default(true)->helperText('Kolom nonaktif disembunyikan; isinya tetap tersimpan.'),
            ]);
    }

    private static function isSelect(Get $get, ?VoterField $record): bool
    {
        if ($record?->is_builtin === true) {
            return false;
        }

        $type = $get('type') ?? $record?->type;

        return ($type instanceof VoterFieldType ? $type : VoterFieldType::tryFrom((string) $type)) === VoterFieldType::Select;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->reorderable('sort')
            ->paginated(false)
            ->columns([
                TextColumn::make('label')
                    ->label('Kolom')
                    ->weight('bold')
                    ->description(fn (VoterField $record): string => 'Judul di Excel: '.$record->importHeader()),
                TextColumn::make('type')
                    ->label('Jenis')
                    ->state(fn (VoterField $record): string => $record->is_builtin ? 'Bawaan' : $record->type->getLabel())
                    ->badge()
                    ->color(fn (VoterField $record): string => $record->is_builtin ? 'gray' : 'info')
                    ->description(fn (VoterField $record): ?string => $record->choices() !== [] ? implode(', ', $record->choices()) : null),
                ToggleColumn::make('is_active')->label('Aktif')->afterStateUpdated(fn (VoterField $record) => static::logToggle($record)),
                ToggleColumn::make('is_required')->label('Wajib')->afterStateUpdated(fn (VoterField $record) => static::logToggle($record)),
                ToggleColumn::make('show_on_desk')->label('Di Meja Izin')->afterStateUpdated(fn (VoterField $record) => static::logToggle($record)),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateDataUsing(fn (array $data): array => [...$data, 'options' => app(VoterFieldManager::class)->cleanOptions($data['options'] ?? null)])
                    ->after(fn (VoterField $record) => static::logToggle($record)),
                DeleteAction::make()
                    ->modalHeading(fn (VoterField $record): string => "Hapus kolom {$record->label}?")
                    ->modalDescription('Kolom dan isinya di semua pemilih ikut terhapus. Bila hanya ingin disembunyikan, matikan saja (Aktif).')
                    ->modalSubmitActionLabel('Ya, hapus')
                    ->action(function (VoterField $record, DeleteAction $action): void {
                        try {
                            app(VoterFieldManager::class)->delete($record, auth()->user());
                        } catch (VotingException $exception) {
                            Notification::make()->title($exception->getMessage())->danger()->persistent()->send();
                            $action->cancel();

                            return;
                        }

                        $action->success();
                    })
                    ->successNotificationTitle('Kolom dihapus.'),
            ]);
    }

    private static function logToggle(VoterField $record): void
    {
        app(AuditLogger::class)->log('voter_field.updated', $record, meta: $record->only(['key', 'label', 'is_active', 'is_required', 'show_on_desk', 'options']));
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageVoterFields::route('/'),
        ];
    }
}
