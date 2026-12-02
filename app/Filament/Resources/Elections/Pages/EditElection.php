<?php

namespace App\Filament\Resources\Elections\Pages;

use App\Enums\ElectionStatus;
use App\Filament\Pages\ControlRoom;
use App\Filament\Resources\Elections\ElectionResource;
use App\Filament\Support\ElectionChecklist;
use App\Filament\Support\Reauthenticate;
use App\Filament\Support\ReloadPage;
use App\Models\AppSetting;
use App\Models\Election;
use App\Services\AuditLogger;
use App\Services\Results\QuickCount;
use App\Services\SiteLogoProcessor;
use App\Services\Voting\ElectionLifecycle;
use App\Services\Voting\VotingException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;
use RuntimeException;

/**
 * @property Election $record
 */
class EditElection extends EditRecord
{
    protected static string $resource = ElectionResource::class;

    /**
     * Dikirim tab Surat suara / Panitia setelah ada perubahan, agar daftar periksa ikut diperbarui.
     */
    public const PREPARATION_UPDATED = 'election-preparation-updated';

    #[On(self::PREPARATION_UPDATED)]
    public function refreshPreparation(): void
    {
        $this->record->refresh();
    }

    /**
     * Halaman ini juga tempat tombol Status (Jeda/Tutup/Batalkan), jadi Super Admin harus tetap
     * bisa membukanya setelah pemilihan dimulai. Isian konfigurasi tetap terkunci sesuai status.
     */
    protected function authorizeAccess(): void
    {
        abort_unless(static::getResource()::canView($this->getRecord()), 403);
    }

    /**
     * Penjelasan singkat di bawah judul: apa yang dilakukan di tahap ini.
     */
    public function getSubheading(): ?string
    {
        $dadakan = $this->record->isDadakan();

        return match ($this->record->status) {
            // Draf/Siap: langkah-langkahnya tampil sebagai daftar periksa di bawah judul.
            ElectionStatus::Draft, ElectionStatus::Ready => null,
            ElectionStatus::Berlangsung, ElectionStatus::Paused => 'Pemilihan sedang berlangsung, jadi pengaturan dikunci agar tidak berubah di tengah acara. Untuk menjeda atau menutup: tombol Status di kanan atas.'
                .($dadakan ? ' Buka/tutup voting dari Ruang Kendali.' : ''),
            ElectionStatus::Cancelled => 'Pemilihan ini dibatalkan. Datanya tetap tersimpan; lihat tab Riwayat.',
            default => 'Pemilihan sudah ditutup; pengaturan dikunci. Lanjutkan dari menu Layar Hasil dan Verifikasi & Publikasi.',
        };
    }

    /**
     * Isi halaman: daftar periksa persiapan (Draf/Siap). Nama dan pengaturan diubah lewat tombol
     * "Nama & pengaturan"; surat suara, panitia, dan riwayat ada di tab di bawah.
     */
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.elections.checklist')
                ->viewData(fn (): array => ['steps' => ElectionChecklist::steps($this->record)])
                ->visible(fn (): bool => $this->isConfigurable()),
        ]);
    }

    protected function getFormActions(): array
    {
        return [];
    }

    /**
     * Saklar tampil/sembunyi di portal publik. Bisa diubah kapan saja (juga setelah diumumkan), tercatat di audit.
     */
    private function publicListingAction(): Action
    {
        return Action::make('publicListing')
            ->label(fn (): string => $this->record->isPublic() ? 'Tampil di halaman publik' : 'Tidak tampil di halaman publik')
            ->icon(fn (): string => $this->record->isPublic() ? 'heroicon-o-globe-alt' : 'heroicon-o-eye-slash')
            ->color(fn (): string => $this->record->isPublic() ? 'success' : 'gray')
            // Pemilihan batal/arsip tidak pernah tampil di halaman publik, jadi saklarnya tidak berpengaruh.
            ->visible(fn (): bool => (auth()->user()?->isSuperAdmin() ?? false)
                && ! in_array($this->record->status, [ElectionStatus::Cancelled, ElectionStatus::Archived], true))
            ->requiresConfirmation()
            ->modalHeading(fn (): string => $this->record->isPublic() ? 'Sembunyikan dari halaman publik?' : 'Tampilkan di halaman publik?')
            ->modalDescription(fn (): string => $this->record->isPublic()
                ? 'Pemilihan ini dan hasilnya tidak lagi muncul di halaman publik. Data tidak berubah.'
                : 'Pemilihan ini muncul di halaman publik. Hasilnya (yang ditetapkan, perolehan suara tiap calon, dan partisipasi) muncul setelah diumumkan.')
            ->modalSubmitActionLabel(fn (): string => $this->record->isPublic() ? 'Sembunyikan' : 'Tampilkan')
            ->action(function (): void {
                $show = ! $this->record->isPublic();
                $this->record->forceFill(['settings' => array_merge($this->record->settings ?? [], ['show_public' => $show])])->save();

                app(AuditLogger::class)->log('election.public_listing', $this->record, $this->record, meta: ['show_public' => $show]);

                Notification::make()->title($show ? 'Tampil di halaman publik.' : 'Disembunyikan dari halaman publik.')->success()->send();
            });
    }

    /**
     * Saklar quick count di portal publik (keputusan rapat panitia 17 Okt 2026): angka sementara tiap calon dan
     * partisipasi selama voting, diperbarui tiap 10 menit. Bisa dinyalakan/dimatikan kapan saja, tercatat di audit.
     */
    /**
     * Saklar tombol "Detail" (visi & misi di jendela) pada kartu Kenali calon dan quick count portal publik (pilihan pemilik 2026-10-19). Bawaan mati: hanya foto,
     * nomor, dan nama. Visi & misi selalu tetap ada di surat suara pemilih.
     */
    private function publicProfilesAction(): Action
    {
        $on = fn (): bool => (bool) $this->record->setting('public_profiles');

        return Action::make('publicProfiles')
            ->label(fn (): string => $on() ? 'Visi & misi publik: tampil' : 'Visi & misi publik: tidak')
            ->icon('heroicon-o-document-text')
            ->color(fn (): string => $on() ? 'success' : 'gray')
            ->visible(fn (): bool => (auth()->user()?->isSuperAdmin() ?? false) && $this->record->isPublic() && $this->beforeOfficialResults())
            ->requiresConfirmation()
            ->modalHeading(fn (): string => $on() ? 'Sembunyikan visi & misi dari halaman publik?' : 'Tampilkan visi & misi di halaman publik?')
            ->modalDescription(fn (): string => $on()
                ? 'Tombol "Detail" hilang dari kartu calon dan quick count. Visi & misi tetap ada di surat suara pemilih.'
                : 'Setiap calon yang mengisi visi & misi mendapat tombol "Detail" di kartu Kenali calon dan quick count; warga mengetuknya untuk membaca visi & misi di jendela kecil.')
            ->modalSubmitActionLabel(fn (): string => $on() ? 'Sembunyikan' : 'Tampilkan')
            ->action(function () use ($on): void {
                $enable = ! $on();
                $this->record->forceFill(['settings' => array_merge($this->record->settings ?? [], ['public_profiles' => $enable])])->save();

                app(AuditLogger::class)->log('election.public_profiles', $this->record, $this->record, meta: ['enabled' => $enable]);

                Notification::make()->title($enable ? 'Visi & misi tampil di halaman publik.' : 'Visi & misi disembunyikan dari halaman publik.')->success()->send();
            });
    }

    private function quickCountAction(): Action
    {
        $on = fn (): bool => (bool) $this->record->setting('public_quick_count');

        return Action::make('quickCount')
            ->label(fn (): string => $on() ? 'Quick count: aktif' : 'Quick count: mati')
            ->icon('heroicon-o-chart-bar')
            ->color(fn (): string => $on() ? 'success' : 'gray')
            ->visible(fn (): bool => (auth()->user()?->isSuperAdmin() ?? false) && $this->record->isPublic() && $this->beforeOfficialResults())
            ->requiresConfirmation()
            ->modalHeading(fn (): string => $on() ? 'Matikan quick count?' : 'Nyalakan quick count di halaman publik?')
            ->modalDescription(fn (): string => $on()
                ? 'Angka sementara tidak lagi tampil di halaman publik. Hasil resmi tetap tampil setelah diumumkan.'
                : 'Selama voting, halaman publik menampilkan perolehan sementara tiap calon (RW dan tiap RT) dan partisipasi, diperbarui serentak tiap '.app(QuickCount::class)->intervalMinutes($this->record).' menit (bisa diubah) dan ditandai "belum resmi". Angka sementara bisa memengaruhi warga yang belum memilih.')
            ->modalSubmitActionLabel(fn (): string => $on() ? 'Matikan' : 'Nyalakan')
            ->action(function () use ($on): void {
                $enable = ! $on();
                $this->record->forceFill(['settings' => array_merge($this->record->settings ?? [], ['public_quick_count' => $enable])])->save();

                app(AuditLogger::class)->log('election.quick_count', $this->record, $this->record, meta: ['enabled' => $enable]);

                Notification::make()->title($enable ? 'Quick count dinyalakan.' : 'Quick count dimatikan.')->success()->send();
            });
    }

    /**
     * Jarak pembaruan angka quick count; bisa diubah kapan saja selama quick count aktif, berlaku di pembaruan berikutnya.
     */
    private function quickCountIntervalAction(): Action
    {
        $minutes = fn (): int => app(QuickCount::class)->intervalMinutes($this->record);

        return Action::make('quickCountInterval')
            ->label(fn (): string => "Quick count tiap {$minutes()} menit")
            ->icon('heroicon-o-clock')
            ->color('gray')
            ->visible(fn (): bool => (auth()->user()?->isSuperAdmin() ?? false) && (bool) $this->record->setting('public_quick_count') && $this->record->isPublic() && $this->beforeOfficialResults())
            ->modalHeading('Jarak pembaruan quick count')
            ->modalDescription('Angka semua RT di halaman publik berganti serentak tiap jarak ini. Makin pendek makin cepat terlihat, tetapi pilihan warga yang baru keluar bilik lebih mudah ditebak.')
            ->modalSubmitActionLabel('Simpan')
            ->fillForm(fn (): array => ['minutes' => $minutes()])
            ->schema([
                Select::make('minutes')
                    ->label('Perbarui tiap')
                    ->options(collect(QuickCount::INTERVAL_OPTIONS)->mapWithKeys(fn (int $option): array => [$option => "{$option} menit"])->all())
                    ->required()
                    ->native(false),
            ])
            ->action(function (array $data): void {
                $this->record->forceFill(['settings' => array_merge($this->record->settings ?? [], ['quick_count_minutes' => (int) $data['minutes']])])->save();

                app(AuditLogger::class)->log('election.quick_count_interval', $this->record, $this->record, meta: ['minutes' => (int) $data['minutes']]);

                Notification::make()->title("Quick count diperbarui tiap {$data['minutes']} menit.")->success()->send();
            });
    }

    /**
     * Logo khusus pemilihan ini (tampil selama pemilihan aktif); kosong = logo Pengaturan Tampilan.
     */
    private function logoAction(): Action
    {
        return Action::make('electionLogo')
            ->label('Logo pemilihan')
            ->icon('heroicon-o-photo')
            ->color('gray')
            ->modalHeading('Logo pemilihan')
            ->modalDescription('Tampil di halaman publik dan panel selama pemilihan ini aktif. PNG persegi berlatar transparan paling bagus.')
            ->modalSubmitActionLabel('Simpan')
            ->schema([
                FileUpload::make('logo')
                    ->label('Unggah logo')
                    ->image()
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->maxSize(2048)
                    ->disk('local')
                    ->directory('unggahan-sementara')
                    ->visibility('private'),
                Toggle::make('remove')
                    ->label('Hapus logo pemilihan (pakai logo Pengaturan Tampilan)')
                    ->visible(fn (): bool => filled(data_get($this->record->settings, 'branding.'.AppSetting::LOGO_PATH))),
            ])
            ->action(function (array $data): void {
                $processor = app(SiteLogoProcessor::class);

                try {
                    if (filled($data['logo'] ?? null)) {
                        $processor->replace($data['logo'], $this->record);
                    } elseif ($data['remove'] ?? false) {
                        $processor->removeFromElection($this->record);
                    }
                } catch (RuntimeException $exception) {
                    Notification::make()->title('Logo tidak bisa dipakai')->body($exception->getMessage())->danger()->send();

                    return;
                }

                $this->record->refresh();
                Notification::make()->title('Logo pemilihan disimpan.')->success()->send();
            });
    }

    private function settingsAction(): Action
    {
        return Action::make('settings')
            ->label('Nama & pengaturan')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->visible(fn (): bool => $this->isConfigurable())
            ->modalHeading('Nama & pengaturan pemilihan')
            ->modalSubmitActionLabel('Simpan')
            ->fillForm(fn (): array => [
                'name' => $this->record->name,
                'mode' => $this->record->mode,
                'settings' => $this->record->settings ?? [],
            ])
            ->schema(ElectionResource::settingsComponents())
            ->action(function (array $data): void {
                $this->handleRecordUpdate($this->record, $data);
                $this->record->refresh();
                Notification::make()->title('Pengaturan disimpan.')->success()->send();
            });
    }

    /**
     * Quick count dan tombol Detail (visi & misi) hanya berpengaruh sampai hasil resmi diumumkan; setelah itu
     * halaman publik menampilkan hasil resmi, dan pemilihan batal/arsip tidak tampil sama sekali.
     */
    private function beforeOfficialResults(): bool
    {
        return ! in_array($this->record->status, [ElectionStatus::Published, ElectionStatus::Unpublished, ElectionStatus::Cancelled, ElectionStatus::Archived], true);
    }

    private function isConfigurable(): bool
    {
        return $this->record->status->allowsConfigurationChanges();
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->settingsAction(),
            $this->logoAction(),
            $this->publicListingAction(),
            $this->publicProfilesAction(),
            $this->quickCountAction(),
            $this->quickCountIntervalAction(),

            Action::make('controlRoom')
                ->label('Buka Ruang Kendali')
                ->icon('heroicon-o-play-circle')
                ->url(fn (): string => ControlRoom::getUrl(['pemilihan' => $this->record->public_id]))
                ->visible(fn (): bool => $this->record->isDadakan() && $this->record->status !== ElectionStatus::Draft),

            Action::make('markReady')
                ->label('Tandai Siap')
                ->icon('heroicon-o-check-badge')
                ->color('info')
                ->visible(fn (): bool => $this->record->status === ElectionStatus::Draft)
                ->requiresConfirmation()
                ->modalHeading('Tandai pemilihan Siap?')
                ->modalDescription(fn (): string => $this->readinessText())
                ->action(fn () => $this->runLifecycle(fn (ElectionLifecycle $lifecycle) => $lifecycle->markReady($this->record, auth()->user()), 'Pemilihan ditandai Siap.')),

            Action::make('backToDraft')
                ->label('Kembali ke Draf')
                ->color('gray')
                ->visible(fn (): bool => $this->record->status === ElectionStatus::Ready)
                ->requiresConfirmation()
                ->action(fn () => $this->runLifecycle(fn (ElectionLifecycle $lifecycle) => $lifecycle->backToDraft($this->record, auth()->user()), 'Pemilihan kembali ke Draf.')),

            Action::make('start')
                ->label('Mulai Pemilihan')
                ->icon('heroicon-o-play')
                ->color('success')
                ->visible(fn (): bool => $this->record->status === ElectionStatus::Ready)
                ->modalHeading('Mulai pemilihan?')
                ->modalDescription(fn (): string => $this->record->isDadakan()
                    ? 'Surat suara dan kandidat terkunci setelah dimulai. Voting di HP baru terbuka saat Anda membuka gelombang di Ruang Kendali.'
                    : 'Surat suara, calon, dan daftar pemilih dikunci setelah dimulai. Meja Izin tiap RT langsung bisa memberi izin ke bilik.')
                ->schema([Reauthenticate::field()])
                ->action(fn () => $this->runLifecycle(fn (ElectionLifecycle $lifecycle) => $lifecycle->start($this->record, auth()->user()), 'Pemilihan dimulai.')),

            ActionGroup::make([
                Action::make('pause')
                    ->label('Jeda Pemilihan')
                    ->icon('heroicon-o-pause')
                    ->color('warning')
                    ->visible(fn (): bool => $this->record->status === ElectionStatus::Berlangsung)
                    ->schema([Textarea::make('note')->label('Alasan jeda')->required()->maxLength(500)])
                    ->action(fn (array $data) => $this->runLifecycle(fn (ElectionLifecycle $lifecycle) => $lifecycle->pause($this->record, auth()->user(), $data['note']), 'Pemilihan dijeda.')),

                Action::make('resume')
                    ->label('Lanjutkan Pemilihan')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->visible(fn (): bool => $this->record->status === ElectionStatus::Paused)
                    ->requiresConfirmation()
                    ->action(fn () => $this->runLifecycle(fn (ElectionLifecycle $lifecycle) => $lifecycle->resume($this->record, auth()->user()), 'Pemilihan dilanjutkan.')),

                Action::make('close')
                    ->label('Tutup Pemilihan')
                    ->icon('heroicon-o-lock-closed')
                    ->color('danger')
                    ->visible(fn (): bool => $this->record->status->isLive())
                    ->modalHeading('Tutup pemilihan?')
                    ->modalDescription(fn (): string => $this->record->isDadakan()
                        ? 'Tidak ada suara baru yang diterima dan Pulihkan Hak Pilih tidak bisa lagi dilakukan. Tindakan ini tidak bisa dibatalkan.'
                        : 'Tidak ada suara baru yang diterima: izin di meja dihentikan dan semua laptop meja/bilik dilepas. Tindakan ini tidak bisa dibatalkan.')
                    ->modalSubmitActionLabel('Ya, tutup pemilihan')
                    ->schema([Reauthenticate::field()])
                    ->action(fn () => $this->runLifecycle(fn (ElectionLifecycle $lifecycle) => $lifecycle->close($this->record, auth()->user()), 'Pemilihan ditutup.')),

                Action::make('cancel')
                    ->label('Batalkan Pemilihan')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (): bool => in_array($this->record->status, [ElectionStatus::Ready, ElectionStatus::Berlangsung, ElectionStatus::Paused, ElectionStatus::Ditutup, ElectionStatus::Verifikasi], true))
                    ->modalHeading('Batalkan pemilihan?')
                    ->modalDescription('Data dan suara tetap tersimpan, tetapi pemilihan tidak bisa dilanjutkan.')
                    ->schema([
                        Textarea::make('note')->label('Alasan pembatalan')->required()->maxLength(500),
                        Reauthenticate::field(),
                    ])
                    ->action(fn (array $data) => $this->runLifecycle(fn (ElectionLifecycle $lifecycle) => $lifecycle->cancel($this->record, auth()->user(), $data['note']), 'Pemilihan dibatalkan.')),
            ])->label('Status')->icon('heroicon-o-adjustments-horizontal')->button()->color('gray'),

            // Setelah gladi: hapus jejak voting, kembali ke Draf (calon, surat suara, pemilih, akun tetap).
            Action::make('resetToDraft')
                ->label('Ulang dari awal')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(fn (): bool => (auth()->user()?->isSuperAdmin() ?? false)
                    && in_array($this->record->status, ElectionLifecycle::RESETTABLE, true))
                ->modalHeading('Ulang pemilihan ini dari awal?')
                ->modalDescription(fn (): string => ($this->record->published_at !== null
                    ? 'PERHATIAN: hasil pemilihan ini SUDAH DIUMUMKAN dan akan ikut dihapus dari halaman publik. Lakukan hanya untuk gladi; jangan untuk pemilihan sungguhan. '
                    : '')
                    .'Untuk membersihkan gladi/uji coba, boleh langsung tanpa Tutup. Semua suara, izin, koreksi, peserta hadir, quick count, hasil, dan berita acara pemilihan ini DIHAPUS, lalu pemilihan kembali ke Draf dan semua warga kembali "belum memilih". Calon, surat suara, data pemilih, akun, dan laptop meja/bilik yang terpasang TETAP: tekan Tandai Siap lagi, laptop langsung siap. Tidak bisa dibatalkan; tercatat di audit log dan semua Super Admin diberi tahu.')
                ->modalSubmitActionLabel('Ya, ulang dari awal')
                ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
                ->schema([
                    TextInput::make('confirm_name')
                        ->label(fn (): string => 'Ketik nama pemilihan untuk memastikan: '.$this->record->name)
                        ->required()
                        ->in(fn (): array => [$this->record->name])
                        ->validationMessages(['in' => 'Nama tidak sama persis.']),
                    Reauthenticate::field(),
                ])
                ->action(fn () => $this->runLifecycle(
                    fn (ElectionLifecycle $lifecycle) => $lifecycle->resetToDraft($this->record, auth()->user()),
                    'Pemilihan kembali ke Draf. Semua jejak voting gladi sudah dihapus.',
                )),

            // Tidak menonjol (abu-abu, garis tepi) agar tidak tertukar dengan tombol utama; konfirmasinya tetap merah.
            DeleteAction::make()
                ->label('Hapus')
                ->color('gray')
                ->outlined()
                ->modalIconColor('danger')
                ->modalSubmitAction(fn (Action $action): Action => $action->color('danger'))
                ->modalDescription('Surat suara, calon, foto calon, dan penugasan panitia pemilihan ini ikut terhapus. Tidak bisa dibatalkan.')
                ->using(function (Election $record): bool {
                    ElectionResource::deleteWithCandidatePhotos($record);

                    return true;
                }),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(static::getResource()::canEdit($record), 403);

        $before = $record->only(['name', 'settings']);
        $data['settings'] = ElectionResource::mergeSettings($data['settings'] ?? null, $record->settings);
        $record->update($data);

        app(AuditLogger::class)->log('election.updated', $record, $record, meta: [
            'before' => $before,
            'after' => $record->only(['name', 'settings']),
        ]);

        return $record;
    }

    private function readinessText(): string
    {
        $lifecycle = app(ElectionLifecycle::class);
        $problems = $lifecycle->readinessProblems($this->record);
        $warnings = $lifecycle->readinessWarnings($this->record);

        if ($problems !== []) {
            return 'Belum bisa: '.implode(' ', $problems);
        }

        return $warnings === [] ? 'Semua syarat terpenuhi.' : 'Catatan: '.implode(' ', $warnings);
    }

    /**
     * @param  callable(ElectionLifecycle): void  $callback
     */
    private function runLifecycle(callable $callback, string $successMessage): void
    {
        try {
            $callback(app(ElectionLifecycle::class));
        } catch (VotingException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($successMessage)->success()->send();
        ReloadPage::now($this);
    }
}
