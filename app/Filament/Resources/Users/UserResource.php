<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Support\PasswordHint;
use App\Filament\Support\Workspace;
use App\Models\Unit;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Password;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Persiapan';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'akun';

    protected static ?string $pluralModelLabel = 'Akun';

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * @return array<string, string>
     */
    public static function roleOptions(): array
    {
        return [
            User::ROLE_SUPER_ADMIN => 'Super Admin',
            User::ROLE_STAFF => 'Staf pemilihan (Panitia / Petugas Pintu, ditugaskan per pemilihan)',
            User::ROLE_ADMIN_RT => ($group = Workspace::groupLabel()) === 'RT' ? 'Admin RT (satu akun = satu RT)' : "Petugas {$group} (satu akun = satu {$group})",
        ];
    }

    /**
     * Label peran ringkas untuk tabel (penjelasan lengkap di roleOptions()).
     *
     * @return array<string, string>
     */
    public static function roleShortLabels(): array
    {
        return [
            User::ROLE_SUPER_ADMIN => 'Super Admin',
            User::ROLE_STAFF => 'Staf pemilihan',
            User::ROLE_ADMIN_RT => Workspace::groupLabel() === 'RT' ? 'Admin RT' : 'Petugas '.Workspace::groupLabel(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function permissionOptions(): array
    {
        return [
            User::PERMISSION_MANAGE_VOTERS => 'Kelola data pemilih RT',
            User::PERMISSION_DESK => 'Petugas Meja Izin (hanya dari laptop meja RT-nya)',
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Akun')
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->label('Nama')->required()->maxLength(120),
                        TextInput::make('email')->label('Email (untuk login)')->email()->required()->maxLength(190)->unique(ignoreRecord: true),
                        TextInput::make('password')
                            ->label('Password sementara')
                            ->helperText(PasswordHint::TEXT.'. Pengguna wajib menggantinya saat login pertama.')
                            ->password()
                            ->revealable()
                            ->rule(Password::default())
                            ->required()
                            ->visibleOn('create'),
                        Select::make('role')
                            ->label('Peran')
                            ->options(static::roleOptions())
                            ->live()
                            ->required(),
                        Select::make('unit_id')
                            ->label(fn (): string => Workspace::groupLabel())
                            ->options(fn (): array => Unit::query()->ofElection(Workspace::managedElection())->orderBy('sort')->pluck('name', 'id')->all())
                            ->visible(fn (Get $get): bool => $get('role') === User::ROLE_ADMIN_RT)
                            ->required(fn (Get $get): bool => $get('role') === User::ROLE_ADMIN_RT),
                        CheckboxList::make('permissions')
                            ->label(fn (): string => Workspace::groupLabel() === 'RT' ? 'Izin Admin RT' : 'Izin Petugas '.Workspace::groupLabel())
                            ->options(static::permissionOptions())
                            // Umumnya satu akun per RT memegang keduanya; tanpa izin sama sekali akun tidak bisa apa-apa.
                            ->default(array_keys(static::permissionOptions()))
                            ->visible(fn (Get $get): bool => $get('role') === User::ROLE_ADMIN_RT)
                            ->required(fn (Get $get): bool => $get('role') === User::ROLE_ADMIN_RT)
                            ->validationMessages(['required' => 'Centang minimal satu izin.'])
                            ->helperText('Biasanya keduanya (satu akun untuk data pemilih dan Meja Izin RT). Petugas meja relawan cukup diberi izin Petugas Meja saja.'),
                        Toggle::make('is_active')->label('Aktif')->default(true)->visibleOn('edit'),
                        // Opsional (keputusan pemilik 2026-10-28): bawaan tidak wajib ganti password.
                        Toggle::make('must_change_password')
                            ->label('Wajib ganti password saat login berikutnya')
                            ->helperText('Bila dinyalakan, pengguna harus membuat password sendiri sebelum bisa memakai aplikasi.')
                            ->default(false)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Hanya akun pemilihan yang dimasuki: akun tanpa kelompok (Super Admin, staf) dan petugas kelompok pemilihan itu.
     */
    public static function getEloquentQuery(): Builder
    {
        $election = Workspace::managedElection();

        return parent::getEloquentQuery()->when($election !== null, fn (Builder $query): Builder => $query->where(
            fn (Builder $query): Builder => $query->whereNull('unit_id')->orWhereIn('unit_id', Unit::query()->ofElection($election)->select('id'))
        ));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->weight('bold'),
                TextColumn::make('email')->label('Email')->searchable(),
                // Label pendek di tabel agar kolom lain tidak terdorong keluar layar; penjelasan lengkap di tooltip.
                TextColumn::make('roles.name')->label('Peran')->badge()
                    ->formatStateUsing(fn (string $state): string => static::roleShortLabels()[$state] ?? $state)
                    ->tooltip(fn (User $record): ?string => static::roleOptions()[$record->roles->first()?->name] ?? null),
                TextColumn::make('unit.name')->label(fn (): string => Workspace::groupLabel())->placeholder('-'),
                TextColumn::make('is_active')->label('Status')->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aktif' : 'Nonaktif')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                IconColumn::make('has_email_authentication')->label('2FA email')->boolean()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_login_at')->label('Login terakhir')->dateTime('d M Y H:i')->placeholder('-'),
            ])
            ->recordActions([
                EditAction::make()->iconButton()->tooltip('Ubah akun'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
