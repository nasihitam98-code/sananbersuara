<?php

namespace App\Filament\Resources\Candidates;

use App\Enums\BallotScope;
use App\Enums\CandidateStatus;
use App\Enums\ElectionMode;
use App\Enums\ElectionStatus;
use App\Filament\Resources\Candidates\Pages\CreateCandidate;
use App\Filament\Resources\Candidates\Pages\EditCandidate;
use App\Filament\Resources\Candidates\Pages\ListCandidates;
use App\Filament\Support\InElectionMenu;
use App\Filament\Support\MediaPicker;
use App\Filament\Support\Workspace;
use App\Models\Ballot;
use App\Models\Candidate;
use App\Models\Election;
use App\Models\GalleryPhoto;
use App\Models\Unit;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CandidatePhotoProcessor;
use App\Services\Candidates\CandidateGallery;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use RuntimeException;
use UnitEnum;

class CandidateResource extends Resource
{
    use InElectionMenu;

    public const ELECTION_MENU_SORT = 2;

    protected static ?string $model = Candidate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Persiapan';

    protected static ?string $modelLabel = 'calon';

    protected static ?string $pluralModelLabel = 'Calon';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 2;

    public static function shouldRegisterNavigation(): bool
    {
        return Workspace::showsInElection();
    }

    /**
     * Surat suara yang masih boleh diisi kandidat (pemilihan Draf/Siap).
     *
     * @return array<int, string>
     */
    public static function editableBallotOptions(): array
    {
        return Ballot::query()
            ->with('election')
            ->whereHas('election', fn (Builder $query) => $query->whereIn('status', [ElectionStatus::Draft, ElectionStatus::Ready])
                ->when(Workspace::current(), fn (Builder $query, ElectionMode $mode): Builder => $query->where('mode', $mode)))
            // Hanya surat suara pemilihan yang sedang dikerjakan (bila sudah dipilih di Beranda).
            ->when(Workspace::election(), fn (Builder $query, Election $election): Builder => $query->where('election_id', $election->id))
            ->get()
            ->mapWithKeys(fn (Ballot $ballot): array => [$ballot->id => "{$ballot->election->name} — {$ballot->title}"])
            ->all();
    }

    /**
     * Surat suara bawaan form calon: dari tautan "Kelola calon", atau satu-satunya pilihan yang ada.
     */
    public static function defaultBallotId(): ?int
    {
        $options = static::editableBallotOptions();
        $requested = request()->integer('surat_suara');

        if ($requested && array_key_exists($requested, $options)) {
            return $requested;
        }

        return count($options) === 1 ? (int) array_key_first($options) : null;
    }

    /**
     * Pemilihan (mode kerja ini, belum dibatalkan/diarsipkan) untuk filter daftar calon, terbaru dulu.
     *
     * @return array<int, string>
     */
    public static function electionFilterOptions(): array
    {
        return static::filterableElections()
            ->mapWithKeys(fn (Election $election): array => [$election->id => "{$election->name} ({$election->status->getLabel()})"])
            ->all();
    }

    /**
     * Bawaan filter: pemilihan yang sedang disiapkan (Draf/Siap), lalu yang berjalan, lalu yang terbaru.
     */
    public static function defaultElectionFilter(): ?int
    {
        $elections = static::filterableElections();
        $focused = Workspace::election();

        if ($focused !== null && $elections->contains(fn (Election $election): bool => $election->is($focused))) {
            return $focused->id;
        }

        return ($elections->first(fn (Election $election): bool => $election->status->allowsConfigurationChanges())
            ?? $elections->first(fn (Election $election): bool => $election->status->isLive())
            ?? $elections->first())?->id;
    }

    /**
     * @return Collection<int, Election>
     */
    private static function filterableElections(): Collection
    {
        return Election::query()
            ->whereNotIn('status', [ElectionStatus::Cancelled, ElectionStatus::Archived])
            ->when(Workspace::current(), fn (Builder $query, ElectionMode $mode): Builder => $query->where('mode', $mode))
            ->tap(Workspace::limitResmiToManaged(...))
            ->latest('id')
            ->get();
    }

    /**
     * Nomor urut berikutnya pada surat suara (untuk surat suara per RT, pilih nomor sendiri per RT).
     */
    public static function nextNumber(mixed $ballotId): ?int
    {
        if (blank($ballotId)) {
            return null;
        }

        return (int) Candidate::query()->where('ballot_id', $ballotId)->max('number') + 1;
    }

    /**
     * Calon yang fotonya masih boleh diubah (pemilihan Draf/Siap, sesuai mode kerja), untuk dropdown.
     *
     * @return array<int, string>
     */
    public static function editableCandidateOptions(): array
    {
        return Candidate::query()
            ->with(['ballot.election', 'unit'])
            ->whereHas('ballot.election', fn (Builder $query) => $query->whereIn('status', [ElectionStatus::Draft, ElectionStatus::Ready])
                ->when(Workspace::current(), fn (Builder $query, ElectionMode $mode): Builder => $query->where('mode', $mode)))
            ->orderBy('ballot_id')
            ->orderBy('unit_id')
            ->orderBy('number')
            ->get()
            ->mapWithKeys(fn (Candidate $candidate): array => [
                $candidate->id => "{$candidate->ballot->title}".($candidate->unit ? " {$candidate->unit->name}" : '')." — {$candidate->displayNumber()} {$candidate->name}",
            ])
            ->all();
    }

    /**
     * Unggah foto calon dari laptop/HP: dipotong persegi agar semua calon tampil seragam.
     */
    public static function photoUploadField(string $name, string $label): FileUpload
    {
        return FileUpload::make($name)
            ->label($label)
            ->image()
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->maxSize((int) config('voting.photo.max_kilobytes'))
            ->imageEditor()
            ->imageEditorAspectRatioOptions(['1:1'])
            ->imageCropAspectRatio('1:1')
            ->automaticallyCropImagesToAspectRatio()
            ->disk('local')
            ->directory('unggahan-sementara')
            ->visibility('private');
    }

    public static function ballotIsPerUnit(mixed $ballotId): bool
    {
        return filled($ballotId) && Ballot::query()->whereKey($ballotId)->where('scope', BallotScope::PerRt)->exists();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Data calon')
                    ->columns(2)
                    ->schema([
                        Select::make('ballot_id')
                            ->label('Surat suara')
                            ->options(fn (): array => static::editableBallotOptions())
                            ->default(fn (): ?int => static::defaultBallotId())
                            ->required()
                            ->in(fn (): array => array_keys(static::editableBallotOptions()))
                            ->live()
                            ->afterStateUpdated(fn (mixed $state, Set $set) => $set('number', static::nextNumber($state)))
                            ->visibleOn('create'),
                        Select::make('unit_id')
                            ->label('RT calon')
                            ->options(fn (): array => Unit::query()->ofElection(Workspace::managedElection())->orderBy('sort')->pluck('name', 'id')->all())
                            ->helperText('Surat suara per RT: calon hanya tampil untuk pemilih RT ini.')
                            ->visible(fn (Get $get, ?Candidate $record): bool => static::ballotIsPerUnit($record?->ballot_id ?? $get('ballot_id')))
                            ->required(fn (Get $get, ?Candidate $record): bool => static::ballotIsPerUnit($record?->ballot_id ?? $get('ballot_id')))
                            ->disabledOn('edit')
                            ->live(),
                        Select::make('origin_unit_id')
                            ->label(fn (): string => 'Asal '.Workspace::groupLabel().' (opsional)')
                            ->options(fn (): array => Unit::query()->ofElection(Workspace::managedElection())->orderBy('sort')->pluck('name', 'id')->all())
                            ->placeholder('Tidak diisi')
                            ->helperText(fn (): string => 'Mis. calon perwakilan '.Workspace::groupLabel().' 03. Tampil di surat suara dan hasil.')
                            ->visible(fn (Get $get, ?Candidate $record): bool => filled($record?->ballot_id ?? $get('ballot_id')) && ! static::ballotIsPerUnit($record?->ballot_id ?? $get('ballot_id'))),
                        TextInput::make('number')
                            ->label('Nomor urut')
                            ->helperText('Terisi otomatis dengan nomor berikutnya; boleh diubah.')
                            ->default(fn (): ?int => static::nextNumber(static::defaultBallotId()))
                            ->numeric()->minValue(1)->maxValue(999)
                            ->required()
                            ->unique(
                                table: 'candidates',
                                column: 'number',
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule, Get $get, ?Candidate $record): Unique => $rule
                                    ->where('ballot_id', $record?->ballot_id ?? $get('ballot_id'))
                                    ->where('unit_id', $record?->unit_id ?? ($get('unit_id') ?: null)),
                            )
                            ->validationMessages(['unique' => 'Nomor urut ini sudah dipakai calon lain di surat suara (dan RT) yang sama.']),
                        TextInput::make('name')
                            ->label('Nama lengkap (tampil di surat suara)')
                            ->required()
                            ->rule(fn (Get $get, ?Candidate $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                                $ballotId = $record?->ballot_id ?? $get('ballot_id');
                                $unitId = $record?->unit_id ?? ($get('unit_id') ?: null);

                                $same = filled($ballotId) && is_string($value)
                                    ? Candidate::sameNameAs((int) $ballotId, $unitId === null ? null : (int) $unitId, $value, $record?->id)
                                    : null;

                                if ($same !== null) {
                                    $fail("Nama ini sama/mirip dengan \"{$same->name}\" (nomor {$same->displayNumber()}). Bila memang orang berbeda, tambahkan keterangan, mis. \"(RT 03)\".");
                                }
                            })
                            ->maxLength(120)
                            ->columnSpanFull(),
                        TextInput::make('running_mate_name')
                            ->label('Nama wakil (opsional)')
                            ->helperText('Isi bila calon berpasangan, mis. Ketua & Wakil Ketua BEM: satu nomor coblos, dua nama dan dua foto.')
                            ->maxLength(120)
                            ->live(debounce: 600)
                            ->columnSpanFull(),
                        Select::make('status')
                            ->label('Status')
                            ->options(CandidateStatus::class)
                            ->default(CandidateStatus::Aktif)
                            ->required()
                            ->visibleOn('edit'),
                    ]),
                Section::make('Visi & misi (opsional)')
                    ->description('Selalu tampil di surat suara (tombol "Lihat visi & misi"). Di halaman publik hanya bila tombol "Visi & misi publik" di halaman pemilihan dinyalakan (tombol Detail per calon).')
                    ->collapsible()
                    ->schema([
                        Textarea::make('vision')
                            ->label('Visi')
                            ->placeholder('Contoh: Mewujudkan RW yang rukun, bersih, dan aman.')
                            ->rows(2)
                            ->maxLength(500),
                        Textarea::make('mission')
                            ->label('Misi')
                            ->helperText('Satu poin per baris.')
                            ->placeholder("Contoh:\nRonda malam rutin bergilir\nKerja bakti sebulan sekali\nLaporan kas terbuka tiap bulan")
                            ->rows(5)
                            ->maxLength(2000),
                    ]),
                Section::make('Foto')
                    ->description('JPG/PNG/WebP, maksimal '.intdiv((int) config('voting.photo.max_kilobytes'), 1024).' MB (foto langsung dari HP boleh). Foto dipotong persegi (1:1) agar semua calon tampil seragam. Wajah di tengah.')
                    ->schema([
                        static::photoUploadField('photo_upload', 'Unggah foto baru')
                            ->helperText('Kosongkan jika tidak ingin mengganti foto.'),
                        MediaPicker::field('gallery_photo_pick')
                            ->helperText('Klik salah satu foto. Dipakai bila tidak mengunggah foto baru di atas.'),
                    ]),
                Section::make('Foto wakil')
                    ->description('Untuk calon berpasangan. Dipotong persegi seperti foto ketua.')
                    ->visible(fn (Get $get): bool => filled($get('running_mate_name')))
                    ->schema([
                        static::photoUploadField('running_mate_photo_upload', 'Unggah foto wakil')
                            ->helperText('Kosongkan jika tidak ingin mengganti foto wakil.'),
                    ]),
            ]);
    }

    /**
     * Geser bagian foto yang terlihat di bingkai (atas/tengah/bawah) tanpa unggah ulang; foto disimpan utuh.
     */
    public static function photoFocusAction(): Action
    {
        return Action::make('photoFocus')
            ->label('Atur posisi foto')
            ->icon(Heroicon::OutlinedArrowsUpDown)
            ->color('gray')
            ->visible(fn (Candidate $record): bool => $record->photo_key !== null)
            ->modalHeading(fn (Candidate $record): string => "Posisi foto {$record->displayNumber()} {$record->name}")
            ->modalDescription('Pilih bagian foto yang terlihat di kartu halaman publik dan bilik. Foto asli tidak berubah; pop-up foto tetap menampilkan foto utuh.')
            ->modalSubmitActionLabel('Simpan')
            ->fillForm(fn (Candidate $record): array => ['photo_focus' => (int) round($record->photo_focus / 10) * 10])
            ->schema(fn (Candidate $record): array => [
                ToggleButtons::make('photo_focus')
                    ->label('Bagian yang terlihat')
                    ->options([0 => 'Paling atas', 10 => '10', 20 => '20', 30 => '30', 40 => '40', 50 => 'Tengah', 60 => '60', 70 => '70', 80 => '80', 90 => '90', 100 => 'Paling bawah'])
                    ->inline()
                    ->required()
                    ->live(),
                View::make('filament.resources.candidates.photo-focus-preview')
                    ->viewData(fn (Get $get): array => ['url' => $record->photoUrl('card'), 'focus' => (int) ($get('photo_focus') ?? 0)]),
            ])
            ->action(function (Candidate $record, array $data): void {
                $record->forceFill(['photo_focus' => min(100, max(0, (int) $data['photo_focus']))])->save();
                Notification::make()->title('Posisi foto disimpan.')->success()->send();
            });
    }

    /**
     * Pasang foto langsung dari baris daftar calon: unggah dari laptop/HP, atau pilih dari Media.
     */
    public static function galleryPhotoAction(): Action
    {
        return Action::make('galleryPhoto')
            ->label('Foto')
            ->icon(Heroicon::OutlinedPhoto)
            ->color('gray')
            ->visible(fn (Candidate $record): bool => static::canEdit($record))
            ->modalHeading(fn (Candidate $record): string => "Foto untuk {$record->displayNumber()} {$record->name}")
            ->modalDescription('Unggah foto dari laptop/HP, atau pilih yang sudah ada di Media. Foto yang diunggah ikut tersimpan di Media. Foto lama calon (bila ada) digantikan.')
            ->modalSubmitActionLabel('Pasang')
            ->modalWidth(Width::SevenExtraLarge)
            ->schema([
                static::photoUploadField('photo_upload', 'Unggah dari laptop/HP')
                    ->requiredWithout('gallery_photo_id')
                    ->validationMessages(['required_without' => 'Unggah foto atau pilih satu foto dari Media.']),
                MediaPicker::field('gallery_photo_id'),
            ])
            ->action(function (Candidate $record, array $data): void {
                /** @var User $user */
                $user = auth()->user();

                try {
                    if (filled($data['photo_upload'] ?? null)) {
                        app(CandidateGallery::class)->storeForCandidate($record, $data['photo_upload'], $user);
                    } else {
                        app(CandidateGallery::class)->assign($record, GalleryPhoto::query()->findOrFail($data['gallery_photo_id']), $user);
                    }
                } catch (RuntimeException $exception) {
                    Notification::make()->title('Foto ditolak: '.$exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title("Foto dipasang ke {$record->displayNumber()} {$record->name}.")->success()->send();
            });
    }

    public static function table(Table $table): Table
    {
        return $table
            // Dikelompokkan: surat suara (urutan di bilik), lalu RT, lalu nomor urut, agar calon RT dan RW tidak berselang-seling.
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderBy(Ballot::query()->select('sort')->whereColumn('ballots.id', 'candidates.ballot_id'))
                ->orderBy(Unit::query()->select('sort')->whereColumn('units.id', 'candidates.unit_id'))
                ->orderBy('number'))
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['ballot.election', 'unit', 'originUnit'])
                // Calon dari pemilihan yang dibatalkan/diarsipkan tidak ikut ditampilkan.
                ->whereHas('ballot.election', fn (Builder $election): Builder => $election->whereNotIn('status', [ElectionStatus::Cancelled, ElectionStatus::Archived]))
                ->when(Workspace::current(), fn (Builder $query, ElectionMode $mode): Builder => $query->whereHas('ballot.election', fn (Builder $election): Builder => $election->where('mode', $mode)))
                // Pemilihan yang sedang dikerjakan (dipilih di Beranda): hanya calonnya.
                ->when(Workspace::election(), fn (Builder $query, Election $election): Builder => $query->whereHas('ballot', fn (Builder $ballot): Builder => $ballot->where('election_id', $election->id))))
            ->columns([
                ImageColumn::make('photo')
                    ->label('Foto')
                    ->circular()
                    // Calon berpasangan: foto ketua dan wakil bertumpuk.
                    ->stacked()
                    ->state(fn (Candidate $record): array => array_values(array_filter([$record->photoUrl('thumb'), $record->runningMatePhotoUrl('thumb')])))
                    ->defaultImageUrl(fn (Candidate $record): string => 'data:image/svg+xml;utf8,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><rect width="80" height="80" fill="#e2e8f0"/><text x="40" y="50" font-size="28" text-anchor="middle" fill="#4338ca" font-family="sans-serif" font-weight="700">'.e($record->initials()).'</text></svg>')),
                // Edit cepat langsung di tabel; dikunci (dan ditolak di server) setelah pemilihan dimulai.
                TextInputColumn::make('number')
                    ->label('No.')
                    ->sortable()
                    ->type('number')
                    ->extraInputAttributes(['style' => 'width: 4.5rem'])
                    ->extraAttributes(['style' => 'width: 5.5rem'])
                    ->rules(fn (Candidate $record): array => [
                        'required', 'integer', 'min:1', 'max:999',
                        Rule::unique('candidates', 'number')
                            ->where('ballot_id', $record->ballot_id)
                            ->where('unit_id', $record->unit_id)
                            ->ignore($record->id),
                    ])
                    ->validationMessages(['unique' => 'Nomor urut ini sudah dipakai calon lain.'])
                    ->disabled(fn (Candidate $record): bool => ! static::canEdit($record))
                    ->afterStateUpdated(fn (Candidate $record, mixed $state) => static::auditInlineEdit($record, 'number', $state)),
                TextInputColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->extraInputAttributes(['style' => 'min-width: 13rem'])
                    ->rules(fn (Candidate $record): array => [
                        'required', 'string', 'max:120',
                        function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            $same = is_string($value) ? Candidate::sameNameAs($record->ballot_id, $record->unit_id, $value, $record->id) : null;

                            if ($same !== null) {
                                $fail("Sama/mirip dengan \"{$same->name}\" (nomor {$same->displayNumber()}).");
                            }
                        },
                    ])
                    ->disabled(fn (Candidate $record): bool => ! static::canEdit($record))
                    ->afterStateUpdated(fn (Candidate $record, mixed $state) => static::auditInlineEdit($record, 'name', $state)),
                // Calon berpasangan: nama wakil (diubah lewat tombol Ubah).
                TextColumn::make('running_mate_name')
                    ->label('Wakil')
                    ->placeholder('-')
                    ->searchable(),
                // Bila pemilihan hanya punya satu surat suara, kolom ini isinya sama di semua baris: sembunyikan agar tabel muat.
                TextColumn::make('ballot.title')->label('Surat suara')
                    ->visible(fn (): bool => ($election = Workspace::election()) === null || $election->ballots()->count() > 1),
                // Calon Ketua RT: RT-nya. Calon lain (mis. Ketua RW): asal RT bila diisi, agar hasil Ubah langsung terlihat.
                TextColumn::make('rt_label')
                    ->label(fn (): string => Workspace::groupLabel())
                    ->state(fn (Candidate $record): ?string => $record->unit?->name ?? ($record->originUnit ? 'Asal '.$record->originUnit->name : null))
                    ->placeholder('-'),
                SelectColumn::make('origin_unit_id')
                    ->label(fn (): string => 'Asal '.Workspace::groupLabel())
                    ->options(fn (): array => Unit::query()->ofElection(Workspace::managedElection())->orderBy('sort')->pluck('name', 'id')->all())
                    ->placeholder('-')
                    ->extraInputAttributes(['style' => 'width: 7.5rem'])
                    ->toggleable(isToggledHiddenByDefault: true)
                    // Surat suara per RT tidak memakai asal RT.
                    ->disabled(fn (Candidate $record): bool => ! static::canEdit($record) || $record->ballot->scope === BallotScope::PerRt)
                    ->afterStateUpdated(fn (Candidate $record, mixed $state) => static::auditInlineEdit($record, 'origin_unit_id', $state)),
                // Sekilas terlihat calon mana yang belum mengisi visi & misi (diisi lewat Ubah).
                IconColumn::make('has_profile')
                    ->label('Visi & misi')
                    ->state(fn (Candidate $record): bool => $record->hasProfile())
                    ->boolean()
                    ->alignCenter()
                    ->tooltip(fn (Candidate $record): string => $record->hasProfile() ? 'Sudah diisi' : 'Belum diisi. Klik Ubah untuk mengisi.')
                    ->toggleable(),
                TextColumn::make('ballot.election.name')->label('Pemilihan')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->label('Status')->badge(),
            ])
            // Satu pemilihan per tampilan agar calon pemilihan lain tidak tercampur; bawaan = yang sedang disiapkan/berjalan.
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns(3)
            ->paginationPageOptions([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->deferFilters(false)
            ->filters([
                SelectFilter::make('election')
                    ->label('Pemilihan')
                    ->visible(fn (): bool => Workspace::election() === null)
                    ->options(fn (): array => static::electionFilterOptions())
                    ->default(fn (): ?int => static::defaultElectionFilter())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('ballot', fn (Builder $ballot): Builder => $ballot->where('election_id', $data['value']))
                        : $query),
                SelectFilter::make('ballot_id')
                    ->label('Surat suara')
                    ->options(fn (): array => Ballot::query()->with('election')
                        ->when(Workspace::election(), fn (Builder $query, Election $election): Builder => $query->where('election_id', $election->id))
                        ->get()
                        ->mapWithKeys(fn (Ballot $ballot): array => [$ballot->id => Workspace::election() !== null ? $ballot->title : "{$ballot->election->name} — {$ballot->title}"])
                        ->all()),
                Filter::make('without_photo')
                    ->label('Belum ada foto')
                    ->query(fn (Builder $query): Builder => $query->whereNull('photo_key')),
            ])
            // Tombol ikon agar tabel tidak perlu digeser; keterangan muncul saat kursor diarahkan.
            ->recordActions([
                static::galleryPhotoAction()->iconButton()->tooltip('Foto: unggah atau pilih dari Media'),
                static::photoFocusAction()->iconButton()->tooltip('Atur posisi foto (geser bagian yang terlihat)'),
                EditAction::make()->iconButton()->tooltip('Ubah (visi & misi, foto, dll.)'),
                static::deleteAction()->iconButton()->tooltip('Hapus calon'),
            ])
            // Centang beberapa (atau semua) baris lalu hapus sekaligus; aturan hapus tetap diperiksa per calon.
            ->toolbarActions([
                static::deleteSelectedAction(),
            ]);
    }

    /**
     * Hapus calon yang dicentang. Calon yang tidak boleh dihapus (pemilihan sudah dimulai) dilewati.
     */
    public static function deleteSelectedAction(): BulkAction
    {
        return BulkAction::make('deleteSelected')
            ->label('Hapus yang dicentang')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
            ->requiresConfirmation()
            ->modalHeading(fn (Collection $records): string => "Hapus {$records->count()} calon?")
            ->modalDescription('Calon yang dicentang beserta fotonya dihapus dari surat suara. Tindakan ini tidak bisa dibatalkan.')
            ->modalSubmitActionLabel('Ya, hapus')
            ->action(function (Collection $records): void {
                $deleted = 0;

                foreach ($records as $record) {
                    if (! auth()->user()->can('delete', $record)) {
                        continue;
                    }

                    if ($record->photo_key !== null) {
                        app(CandidatePhotoProcessor::class)->remove($record);
                    }

                    $election = $record->ballot->election;
                    $snapshot = $record->only(['number', 'name']);
                    $record->delete();
                    app(AuditLogger::class)->log('candidate.deleted', null, $election, meta: $snapshot + ['via' => 'bulk']);
                    $deleted++;
                }

                $skipped = $records->count() - $deleted;
                Notification::make()
                    ->title("{$deleted} calon dihapus.".($skipped > 0 ? " {$skipped} dilewati (pemilihan sudah dimulai)." : ''))
                    ->status($skipped > 0 ? 'warning' : 'success')
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Setelah edit cepat di tabel tersimpan: catat di audit dan beri tanda "Tersimpan".
     */
    public static function auditInlineEdit(Candidate $record, string $field, mixed $value): void
    {
        app(AuditLogger::class)->log('candidate.updated', $record, $record->ballot->election, meta: [
            'field' => $field,
            'after' => $value,
            'via' => 'tabel',
        ]);

        $label = ['number' => 'Nomor', 'name' => 'Nama', 'origin_unit_id' => 'Asal RT'][$field] ?? $field;

        Notification::make()
            ->title("Tersimpan: {$label} calon nomor {$record->displayNumber()}.")
            ->success()
            ->duration(2500)
            ->send();
    }

    /**
     * Hapus calon dengan konfirmasi; foto ikut dihapus dan tercatat di audit.
     * Hanya tampil selama pemilihan masih Draf/Siap (lihat CandidatePolicy::delete).
     */
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalHeading(fn (Candidate $record): string => "Hapus calon nomor {$record->displayNumber()} {$record->name}?")
            ->modalDescription('Calon dan fotonya dihapus dari surat suara. Tindakan ini tidak bisa dibatalkan.')
            ->modalSubmitActionLabel('Ya, hapus')
            ->before(fn (Candidate $record) => app(CandidatePhotoProcessor::class)->removeAll($record))
            ->after(fn (Candidate $record) => app(AuditLogger::class)->log('candidate.deleted', null, $record->ballot->election, meta: $record->only(['number', 'name'])))
            ->successNotificationTitle('Calon dihapus.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCandidates::route('/'),
            'create' => CreateCandidate::route('/create'),
            'edit' => EditCandidate::route('/{record}/edit'),
        ];
    }
}
