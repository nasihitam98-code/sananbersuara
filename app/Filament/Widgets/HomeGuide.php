<?php

namespace App\Filament\Widgets;

use App\Enums\ElectionMode;
use App\Enums\ElectionStatus;
use App\Filament\Pages\ControlRoom;
use App\Filament\Pages\DeskPage;
use App\Filament\Pages\DevicesPage;
use App\Filament\Pages\DoorDesk;
use App\Filament\Pages\GalleryPage;
use App\Filament\Pages\MonitoringPage;
use App\Filament\Pages\ParticipationPage;
use App\Filament\Pages\ResultScreen;
use App\Filament\Pages\VerificationDesk;
use App\Filament\Resources\Candidates\CandidateResource;
use App\Filament\Resources\Elections\ElectionResource;
use App\Filament\Resources\Units\UnitResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Voters\VoterResource;
use App\Filament\Support\ElectionChecklist;
use App\Filament\Support\QuickStart;
use App\Filament\Support\Reauthenticate;
use App\Filament\Support\Workspace;
use App\Models\Election;
use App\Models\User;
use App\Models\Voter;
use App\Services\Voting\ElectionActivator;
use App\Services\Voting\ElectionPurger;
use App\Services\Voting\ResultsCalculator;
use App\Services\Voting\VotingException;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Beranda: pilih mode dulu (Super Admin), lalu tampilan per mode berisi tahapan pemilihan,
 * tombol yang perlu ditekan sekarang, dan panduan langkah. Langkah dan tombol hanya tampil
 * bila halamannya boleh dibuka pengguna ini.
 */
class HomeGuide extends Widget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    protected string $view = 'filament.widgets.home-guide';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    /**
     * Urutan tahap pemilihan untuk penanda kemajuan.
     *
     * @var array<int, string>
     */
    public const STAGES = ['Persiapan', 'Siap', 'Berlangsung', 'Ditutup', 'Verifikasi', 'Diumumkan'];

    public function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }

    public function mode(): ?ElectionMode
    {
        return Workspace::current();
    }

    /**
     * Pilihan mode untuk layar "Pilih mode".
     *
     * @return array<int, array{mode: ElectionMode, title: string, description: string, examples: string, url: string}>
     */
    public function modeChoices(): array
    {
        $descriptions = [
            ElectionMode::Dadakan->value => ['Rapat / penjaringan', 'Yang hadir didata di pintu, lalu memilih lewat HP dengan nama + PIN.', 'Contoh: penjaringan calon Ketua RW.'],
            ElectionMode::Resmi->value => ['Pemilihan RT + RW di TPS', 'Pemilih terdaftar per RT, diizinkan di meja, memilih di laptop bilik.', 'Contoh: hari H pemilihan Ketua RT dan Ketua RW.'],
        ];

        return collect(Workspace::allowedModes())
            ->map(fn (ElectionMode $mode): array => [
                'mode' => $mode,
                'title' => 'Mode '.$mode->getLabel(),
                'description' => $descriptions[$mode->value][0].'. '.$descriptions[$mode->value][1],
                'examples' => $descriptions[$mode->value][2],
                'url' => route('workspace.switch', strtolower($mode->value)),
            ])
            ->all();
    }

    /**
     * Pemilihan pada mode kerja ini yang boleh dilihat pengguna, terbaru dulu.
     *
     * @return Collection<int, Election>
     */
    public function elections(): Collection
    {
        return Workspace::elections($this->user());
    }

    /**
     * Pemilihan yang sedang dikerjakan (dipilih lewat kartu "Masuk"). Null = tampilkan daftar pemilihan.
     */
    public function primaryElection(): ?Election
    {
        return Workspace::election();
    }

    /**
     * Kartu angka di atas dashboard pemilihan.
     *
     * @return array<int, array{label: string, value: string, icon: string, color: string}>
     */
    public function dashboardStats(Election $election): array
    {
        $candidates = (string) $election->ballots()->withCount('ballotCandidates')->get()->sum('ballot_candidates_count');

        if ($election->mode !== ElectionMode::Dadakan) {
            return array_map(fn (array $item): array => [
                'label' => $item['label'],
                'value' => (string) $item['value'],
                'icon' => 'heroicon-o-chart-bar',
                'color' => 'primary',
            ], $this->preparationSummary($election));
        }

        $participation = app(ResultsCalculator::class)->participation($election, $election->currentRound());

        return [
            ['label' => 'Calon', 'value' => $candidates, 'icon' => 'heroicon-o-user-group', 'color' => 'primary'],
            ['label' => 'Hadir terdata', 'value' => (string) $participation['attendees'], 'icon' => 'heroicon-o-identification', 'color' => 'info'],
            ['label' => 'Sudah memilih', 'value' => (string) $participation['voted'], 'icon' => 'heroicon-o-check-circle', 'color' => 'success'],
            ['label' => 'Partisipasi', 'value' => $participation['percent'].'%', 'icon' => 'heroicon-o-chart-pie', 'color' => 'warning'],
        ];
    }

    /**
     * Ubin akses cepat ke halaman pemilihan ini (hanya yang boleh dibuka pengguna dan relevan dengan tahapnya).
     *
     * @return array<int, array{label: string, description: string, icon: string, url: string, newTab: bool}>
     */
    public function quickLinks(Election $election): array
    {
        $query = ['pemilihan' => $election->public_id];
        $closed = $election->status->allowsResults();
        $dadakan = $election->mode === ElectionMode::Dadakan;

        $links = [
            [ElectionResource::canAccess() && ElectionResource::canView($election), 'Pengaturan pemilihan', 'Nama, surat suara, panitia, riwayat', 'heroicon-o-cog-6-tooth', fn (): string => ElectionResource::getUrl('edit', ['record' => $election]), false],
            [CandidateResource::canAccess(), 'Calon', 'Tambah calon, foto, nomor urut', 'heroicon-o-user-group', fn (): string => CandidateResource::getUrl(), false],
            [$dadakan && DoorDesk::canAccess(), 'Meja Pintu', 'Data warga yang hadir, cetak PIN', 'heroicon-o-identification', fn (): string => DoorDesk::getUrl($query), false],
            [$dadakan && ControlRoom::canAccess(), 'Ruang Kendali', 'Buka/tutup voting, pantau peserta', 'heroicon-o-play-circle', fn (): string => ControlRoom::getUrl($query), false],
            [$dadakan && ControlRoom::canAccess() && ! $closed, 'Layar QR', 'Tampilan proyektor untuk warga', 'heroicon-o-qr-code', fn (): string => route('screens.qr', $election->public_id), true],
            [! $dadakan && DevicesPage::canAccess(), 'Perangkat', 'Laptop meja dan bilik', 'heroicon-o-computer-desktop', fn (): string => DevicesPage::getUrl($query), false],
            [! $dadakan && DeskPage::canAccess(), 'Meja Izin', 'Izinkan pemilih ke bilik', 'heroicon-o-clipboard-document-check', fn (): string => DeskPage::getUrl($query), false],
            [! $dadakan && MonitoringPage::canAccess(), 'Monitoring', 'Semua '.$election->groupLabel().': sudah/belum memilih', 'heroicon-o-chart-bar-square', fn (): string => MonitoringPage::getUrl($query), false],
            [! $dadakan && ParticipationPage::shouldRegisterNavigation() && ParticipationPage::canAccess(), 'Partisipasi', 'Kehadiran per '.$election->groupLabel(), 'heroicon-o-chart-bar-square', fn (): string => ParticipationPage::getUrl($query), false],
            [$closed && ResultScreen::canAccess(), 'Layar Hasil', 'Pengumuman hasil di proyektor', 'heroicon-o-presentation-chart-bar', fn (): string => ResultScreen::getUrl($query), false],
            [$closed && VerificationDesk::canAccess(), 'Verifikasi & Publikasi', 'Tetapkan, berita acara, umumkan', 'heroicon-o-document-check', fn (): string => VerificationDesk::getUrl($query), false],
        ];

        return collect($links)
            ->filter(fn (array $link): bool => $link[0])
            ->map(fn (array $link): array => ['label' => $link[1], 'description' => $link[2], 'icon' => $link[3], 'url' => ($link[4])(), 'newTab' => $link[5]])
            ->values()
            ->all();
    }

    /**
     * Arsip: pemilihan yang dibatalkan/diarsipkan (disembunyikan dari kartu, datanya tetap tersimpan).
     *
     * @return Collection<int, Election>
     */
    public function archivedElections(): Collection
    {
        $user = $this->user();
        $mode = $this->mode();

        if ($mode === null) {
            return collect();
        }

        return Election::query()
            ->where('mode', $mode)
            ->whereIn('status', [ElectionStatus::Cancelled, ElectionStatus::Archived])
            ->when(! $user->isSuperAdmin() && $mode === ElectionMode::Dadakan, fn (Builder $query) => $query
                ->whereHas('staff', fn (Builder $staff) => $staff->where('user_id', $user->id)))
            ->latest('id')
            ->get();
    }

    /**
     * Pemilihan lain yang sedang berlangsung, untuk peringatan dan konfirmasi saat berpindah.
     */
    public function otherLiveElection(?Election $except = null): ?Election
    {
        return Workspace::otherLiveElection($except);
    }

    /**
     * Ringkasan singkat untuk kartu pemilihan.
     */
    public function cardSummary(Election $election): string
    {
        $candidates = $election->ballots()->withCount('ballotCandidates')->get()->sum('ballot_candidates_count');

        if ($election->mode === ElectionMode::Dadakan) {
            $attendees = $election->attendees()->count();

            return "{$candidates} calon · {$attendees} hadir terdata";
        }

        return "{$election->ballots()->count()} surat suara · {$candidates} calon";
    }

    /**
     * "Mulai Pemilihan" satu langkah langsung dari kartu/dashboard; setelahnya pemilihan itu yang dikerjakan.
     */
    public function startElectionAction(): Action
    {
        return QuickStart::action(
            'startElection',
            fn (array $arguments): ?Election => $this->electionFromArguments($arguments),
            fn (Election $election) => Workspace::chooseElection($election),
        )->size('lg');
    }

    /**
     * Hapus pemilihan yang belum pernah dimulai (beserta surat suara, calon, dan foto calonnya).
     */
    public function deleteElectionAction(): Action
    {
        return Action::make('deleteElection')
            ->label('Hapus')
            ->icon('heroicon-m-trash')
            ->color('danger')
            ->link()
            ->visible(fn (array $arguments): bool => ($election = $this->electionFromArguments($arguments)) !== null && $this->user()->can('delete', $election))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Hapus "'.($this->electionFromArguments($arguments)?->name ?? '').'"?')
            ->modalDescription('Surat suara, calon, foto calon, dan penugasan panitia pemilihan ini ikut terhapus. Tidak bisa dibatalkan.')
            ->modalSubmitActionLabel('Ya, hapus')
            ->action(function (array $arguments): void {
                $election = $this->electionFromArguments($arguments);
                abort_unless($election !== null && $this->user()->can('delete', $election), 403);

                $snapshot = $election->only(['name']);
                ElectionResource::deleteWithCandidatePhotos($election);

                Notification::make()->title("Pemilihan \"{$snapshot['name']}\" dihapus.")->success()->send();
            });
    }

    /**
     * Jadikan pemilihan ini yang aktif (dipakai hari-H), atau nonaktifkan. Hanya satu yang aktif.
     */
    public function toggleActiveAction(): Action
    {
        return Action::make('toggleActive')
            ->label(fn (array $arguments): string => $this->electionFromArguments($arguments)?->is_active ? 'Nonaktifkan' : 'Jadikan aktif')
            ->icon(fn (array $arguments): string => $this->electionFromArguments($arguments)?->is_active ? 'heroicon-m-pause-circle' : 'heroicon-m-bolt')
            ->color(fn (array $arguments): string => $this->electionFromArguments($arguments)?->is_active ? 'gray' : 'success')
            ->size('sm')
            ->visible(fn (array $arguments): bool => ($election = $this->electionFromArguments($arguments)) !== null && $this->user()->can('activate', $election))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => ($this->electionFromArguments($arguments)?->is_active ? 'Nonaktifkan "' : 'Aktifkan "').($this->electionFromArguments($arguments)?->name ?? '').'"?')
            ->modalDescription(fn (array $arguments): string => $this->electionFromArguments($arguments)?->is_active
                ? 'Halaman publik, Meja Izin, dan bilik tidak memakai pemilihan mana pun sampai ada yang diaktifkan lagi.'
                : 'Pemilihan ini yang dipakai halaman publik, Meja Izin, bilik, dan Admin RT. Pemilihan aktif lainnya otomatis dinonaktifkan.')
            ->action(function (array $arguments): void {
                $election = $this->electionFromArguments($arguments);
                abort_unless($election !== null && $this->user()->can('activate', $election), 403);
                $activator = app(ElectionActivator::class);

                try {
                    $election->is_active ? $activator->deactivate($election, $this->user()) : $activator->activate($election, $this->user());
                } catch (VotingException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title($election->fresh()->is_active ? "\"{$election->name}\" sekarang aktif." : "\"{$election->name}\" dinonaktifkan.")->success()->send();
            });
    }

    /**
     * Hapus pemilihan Resmi beserta RT/kelompok, pemilih, kolom, calon, suara, dan berita acaranya.
     */
    public function purgeElectionAction(): Action
    {
        return Action::make('purgeElection')
            ->label('Hapus semua data')
            ->icon('heroicon-m-trash')
            ->color('danger')
            ->link()
            ->visible(fn (array $arguments): bool => ($election = $this->electionFromArguments($arguments)) !== null && $this->user()->can('purge', $election))
            ->modalHeading(fn (array $arguments): string => 'Hapus "'.($this->electionFromArguments($arguments)?->name ?? '').'" beserta semua datanya?')
            ->modalDescription('Ikut terhapus permanen: RT/kelompok, data pemilih, kolom data pemilih, calon dan fotonya, surat suara, suara, izin, perangkat, dan berita acara. Akun Admin RT-nya dinonaktifkan (bisa dipakai lagi). Unduh backup dulu di menu Backup & Restore bila datanya masih perlu.')
            ->modalSubmitActionLabel('Ya, hapus semuanya')
            ->schema([
                TextInput::make('confirm_name')
                    ->label('Ketik nama pemilihan persis untuk memastikan')
                    ->required(),
                Reauthenticate::field(),
            ])
            ->action(function (array $data, array $arguments, Action $action): void {
                $election = $this->electionFromArguments($arguments);
                abort_unless($election !== null && $this->user()->can('purge', $election), 403);

                if (trim((string) $data['confirm_name']) !== $election->name) {
                    Notification::make()->title("Nama tidak sama. Ketik persis: {$election->name}")->danger()->send();
                    $action->halt();

                    return;
                }

                try {
                    $counts = app(ElectionPurger::class)->purge($election, $this->user());
                } catch (VotingException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                if (Workspace::election() === null) {
                    Workspace::chooseElection(null);
                }

                Notification::make()
                    ->title("Pemilihan \"{$election->name}\" dihapus.")
                    ->body("{$counts['units']} RT/kelompok, {$counts['voters']} pemilih ikut dihapus; {$counts['accounts']} akun Admin RT dinonaktifkan.")
                    ->success()
                    ->send();
            });
    }

    /**
     * Pemilihan yang sudah pernah dimulai tidak bisa dihapus (riwayat wajib tersimpan); Batalkan
     * menyembunyikannya dari daftar. Pemilihan yang sedang berlangsung dibatalkan dari halamannya sendiri.
     */
    public function cancelElectionAction(): Action
    {
        return QuickStart::cancelAction('cancelElection', fn (array $arguments): ?Election => $this->electionFromArguments($arguments));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function electionFromArguments(array $arguments): ?Election
    {
        return $this->elections()->firstWhere('public_id', $arguments['election'] ?? null);
    }

    public function stageIndex(Election $election): int
    {
        return match ($election->status) {
            ElectionStatus::Draft => 0,
            ElectionStatus::Ready => 1,
            ElectionStatus::Berlangsung, ElectionStatus::Paused => 2,
            ElectionStatus::Ditutup => 3,
            ElectionStatus::Verifikasi, ElectionStatus::Unpublished => 4,
            default => 5,
        };
    }

    /**
     * Tautan per tahap untuk penanda kemajuan. Hanya tahap yang sudah lewat atau sedang
     * berjalan yang bisa diklik, dan hanya bila halamannya boleh dibuka.
     *
     * @return array<int, array{label: string, url: ?string, description: string}>
     */
    public function stages(Election $election): array
    {
        $current = $this->stageIndex($election);
        $dadakan = $election->mode === ElectionMode::Dadakan;
        $query = ['pemilihan' => $election->public_id];
        $edit = ElectionResource::canAccess() ? ElectionResource::getUrl('edit', ['record' => $election]) : null;
        $page = fn (string $page): ?string => $page::canAccess() ? $page::getUrl($query) : null;

        $targets = [
            [$edit, 'Surat suara, calon, dan penugasan diisi.'],
            [$edit ?? ($dadakan ? $page(DoorDesk::class) : $page(DevicesPage::class)), 'Data dikunci (Tandai Siap). Calon masih bisa diubah sampai Mulai.'],
            [$dadakan ? ($page(ControlRoom::class) ?? $page(DoorDesk::class)) : ($page(DeskPage::class) ?? $page(MonitoringPage::class) ?? $page(ParticipationPage::class)), 'Pemilihan dimulai; voting bisa dibuka dan ditutup.'],
            [$page(ResultScreen::class), 'Pemilihan ditutup; hasil boleh ditampilkan.'],
            [$page(VerificationDesk::class), 'Panitia menetapkan yang terpilih/lolos.'],
            [$election->status === ElectionStatus::Published && $election->isShownOnPortal() ? route('public.show', $election->public_id) : null, $election->isPublic() ? 'Hasil tampil di halaman publik.' : 'Hasil diumumkan (tidak tampil di halaman publik).'],
        ];

        return collect(self::STAGES)
            ->map(fn (string $label, int $index): array => [
                'label' => $label,
                'url' => $index <= $current ? $targets[$index][0] : null,
                'description' => $targets[$index][1],
            ])
            ->all();
    }

    /**
     * Ringkasan isi persiapan agar terlihat apa yang sudah disiapkan.
     *
     * @return array<int, array{label: string, value: int}>
     */
    public function preparationSummary(Election $election): array
    {
        $summary = [
            ['label' => 'Surat suara', 'value' => $election->ballots()->count()],
            ['label' => 'Calon', 'value' => $election->ballots()->withCount('ballotCandidates')->get()->sum('ballot_candidates_count')],
        ];

        if ($election->mode === ElectionMode::Dadakan) {
            $summary[] = ['label' => 'Panitia & petugas', 'value' => $election->staff()->count()];
            $summary[] = ['label' => 'Peserta hadir', 'value' => $election->attendees()->count()];
        } else {
            $user = $this->user();
            $summary[] = [
                'label' => $user->isSuperAdmin() ? 'Pemilih terdaftar' : 'Pemilih terdaftar RT Anda',
                'value' => Voter::query()->whereHas('unit', fn (Builder $query) => $query->where('election_id', $election->id))->when(! $user->isSuperAdmin(), fn (Builder $query) => $query->where('unit_id', $user->unit_id))->count(),
            ];
        }

        return $summary;
    }

    /**
     * Petunjuk tahap sekarang + tombol ke halaman yang boleh dibuka (tombol pertama = utama).
     *
     * @return array{hint: string, buttons: array<int, array{label: string, url: string, newTab: bool}>}
     */
    public function nextStep(Election $election): array
    {
        $dadakan = $election->mode === ElectionMode::Dadakan;
        $query = ['pemilihan' => $election->public_id];
        $edit = fn (string $label): ?array => ElectionResource::canAccess() ? [$label, ElectionResource::getUrl('edit', ['record' => $election])] : null;
        $page = fn (string $page, string $label): ?array => $page::canAccess() ? [$label, $page::getUrl($query)] : null;

        // Yang tidak bisa mengelola pemilihan (Panitia, Petugas Pintu, Admin RT) tidak diberi petunjuk tombol yang tidak mereka punya.
        $manager = ElectionResource::canAccess();

        // Draf: petunjuk mengikuti daftar Persiapan (langkah pertama yang belum beres), bukan kalimat tetap.
        $pending = $election->status === ElectionStatus::Draft
            ? collect(ElectionChecklist::steps($election))->first(fn (array $step): bool => ! $step['done'] && $step['url'] !== null)
            : null;

        [$hint, $options] = match ($election->status) {
            ElectionStatus::Draft => match (true) {
                ! $manager => ['Super Admin sedang menyiapkan surat suara dan calon. Menu Anda aktif setelah pemilihan ditandai Siap.', []],
                $pending !== null => ["Berikutnya: {$pending['title']}. {$pending['detail']}", [
                    fn (): array => [$pending['actionLabel'], $pending['url']],
                    fn () => $edit('Buka halaman pemilihan'),
                ]],
                $dadakan => ['Persiapan lengkap. Tandai Siap di halaman pemilihan supaya Meja Pintu bisa mulai mendata warga yang datang.', [
                    fn () => $edit('Buka halaman pemilihan (Tandai Siap)'),
                ]],
                default => ['Persiapan lengkap. Tandai Siap di halaman pemilihan, lalu pasang laptop meja dan bilik.', [
                    fn () => $edit('Buka halaman pemilihan (Tandai Siap)'),
                ]],
            },
            ElectionStatus::Ready => $dadakan
                ? ['Sudah siap. Petugas pintu sudah bisa mendata yang datang. Saat acara dimulai: '
                    .($manager ? 'tekan Mulai Pemilihan di atas (voting langsung dibuka).' : 'pemilihan dimulai oleh Super Admin.'), [
                        fn () => $page(ControlRoom::class, $manager ? 'Buka Ruang Kendali (Mulai Pemilihan)' : 'Buka Ruang Kendali'),
                        fn () => $page(DoorDesk::class, 'Buka Meja Pintu'),
                    ]]
                : [$manager
                    ? 'Sudah siap. Tiap RT memasang laptop Meja sendiri (Meja Izin → Jadikan laptop ini Meja RT) dan laptop bilik (Buat Token). Pantau di Perangkat, lalu klik Mulai Pemilihan.'
                    : 'Sudah siap. Buka Meja Izin: klik Jadikan laptop ini Meja RT (sekali saja), lalu pasang laptop bilik dengan Buat Token di tiap bilik. Pemilihan dimulai oleh Super Admin.', [
                        fn () => $page(DeskPage::class, 'Buka Meja Izin (pasang Meja & bilik)'),
                        fn () => $page(DevicesPage::class, 'Pantau laptop (Perangkat)'),
                        fn () => $edit('Buka halaman pemilihan (Mulai Pemilihan)'),
                    ]],
            ElectionStatus::Berlangsung, ElectionStatus::Paused => $dadakan
                ? [ControlRoom::canAccess()
                    ? 'Pemilihan berjalan. Buka/tutup voting dan tampilkan QR dari Ruang Kendali.'
                    : 'Pemilihan berjalan. Terus data yang datang di Meja Pintu. Warga yang lupa PIN diarahkan ke meja panitia.', [
                        fn () => $page(ControlRoom::class, 'Buka Ruang Kendali'),
                        fn () => $page(DoorDesk::class, 'Buka Meja Pintu'),
                        fn () => $edit('Status: Jeda / Tutup Pemilihan'),
                    ]]
                : ['Pemilihan berjalan. Petugas meja mengizinkan pemilih ke bilik.', [
                    fn () => $page(DeskPage::class, 'Buka Meja Izin'),
                    fn () => $page(MonitoringPage::class, 'Buka Monitoring'),
                    fn () => ParticipationPage::shouldRegisterNavigation() ? $page(ParticipationPage::class, 'Lihat Partisipasi') : null,
                    fn () => $edit('Status: Jeda / Tutup Pemilihan'),
                ]],
            ElectionStatus::Ditutup => ['Pemilihan sudah ditutup. Tampilkan hasil, lalu lanjut ke Verifikasi & Publikasi.', [
                fn () => $page(ResultScreen::class, 'Buka Layar Hasil'),
                fn () => $page(VerificationDesk::class, 'Buka Verifikasi'),
            ]],
            ElectionStatus::Verifikasi, ElectionStatus::Unpublished => ['Tetapkan yang terpilih/lolos, sahkan berita acara, lalu Publish.', [
                fn () => $page(VerificationDesk::class, 'Buka Verifikasi'),
                fn () => $page(ResultScreen::class, 'Buka Layar Hasil'),
            ]],
            ElectionStatus::Published => $election->isPublic()
                ? ['Hasil sudah diumumkan di halaman publik.', [
                    fn (): array => ['Lihat di halaman publik', route('public.show', $election->public_id), true],
                ]]
                : ['Hasil sudah diumumkan. Pemilihan ini tidak tampil di halaman publik (bisa diubah di Pengaturan pemilihan).', []],
            default => ['', []],
        };

        $buttons = collect($options)
            ->map(fn (callable $option): ?array => $option())
            ->filter()
            ->map(fn (array $target): array => ['label' => $target[0], 'url' => $target[1], 'newTab' => $target[2] ?? false])
            ->values()
            ->all();

        return ['hint' => $hint, 'buttons' => $buttons];
    }

    /**
     * Panduan langkah untuk mode kerja ini. Langkah yang halamannya tidak boleh dibuka disembunyikan.
     *
     * @return array<int, array{label: string, detail: string, url: string}>
     */
    public function guideSteps(): array
    {
        $steps = match ($this->mode()) {
            ElectionMode::Dadakan => [
                [ElectionResource::class, 'Buat pemilihan', 'Tambah surat suara, mis. "Calon Ketua RW", berhak: semua yang hadir.'],
                [CandidateResource::class, 'Masukkan calon', 'Satu per satu atau Tambah banyak calon (tempel daftar nama).'],
                [GalleryPage::class, 'Media: unggah foto calon', 'Lalu Pasang otomatis (nama file) atau pilih per calon. Bisa juga langsung dari tombol Foto di daftar Calon.'],
                [ElectionResource::class, 'Tandai Siap (tugaskan panitia bila perlu)', 'Di halaman pemilihan klik Tandai Siap. Ada panitia lain dengan akun sendiri? Tugaskan dulu di tab Panitia & Petugas Pintu. Saat acara dimulai klik Mulai Pemilihan.'],
                [DoorDesk::class, 'Meja Pintu: daftarkan yang hadir', 'Ketik nama, tekan Daftarkan & buat PIN, tulis PIN di kertas.'],
                [ControlRoom::class, 'Ruang Kendali: buka voting', 'Tampilkan Layar QR, tekan BUKA VOTING. Tabel peserta di bawahnya menunjukkan siapa yang belum memilih; mereka ikut sesi berikutnya.'],
                [ResultScreen::class, 'Tutup, lalu Tampilkan Hasil', 'Ranking calon tampil di layar/proyektor.'],
                [VerificationDesk::class, 'Tetapkan yang lolos, lalu Publish', 'Nama yang lolos tampil di halaman publik.'],
            ],
            ElectionMode::Resmi => [
                [UnitResource::class, 'Cek Daftar RT', 'Tambah RT bila jumlahnya lebih dari yang ada (bawaan 9).'],
                [ElectionResource::class, 'Buat pemilihan', 'Surat suara Ketua RT (per RT, maks. 5 calon) dan Ketua RW (semua RT).'],
                [CandidateResource::class, 'Masukkan calon RT tiap RT dan calon RW', ''],
                [GalleryPage::class, 'Media: unggah dan pasang foto calon', ''],
                [UserResource::class, 'Buat akun Admin RT untuk tiap RT', 'Centang izin Kelola data pemilih dan/atau Petugas Meja.'],
                [VoterResource::class, 'Isi data pemilih per RT', 'Satu per satu, Tambah banyak (tempel daftar nama), atau import Excel. Bisa juga oleh Admin RT sendiri sampai Mulai.'],
                [ElectionResource::class, 'Quick count di halaman publik (opsional)', 'Di halaman pemilihan, tombol "Quick count: mati" di kanan atas. Bila aktif, warga melihat angka sementara tiap 10 menit (jaraknya bisa diubah) selama voting.'],
                [DevicesPage::class, 'Tandai Siap, lalu tiap RT memasang laptop', 'Admin RT: Meja Izin → Jadikan laptop ini Meja RT, lalu Buat Token untuk tiap bilik. Pantau di Perangkat, lalu Mulai Pemilihan.'],
                [DeskPage::class, 'Meja Izin: izinkan pemilih ke bilik', 'Daftar RT langsung tampil; saring nama atau No. absen, tekan Izinkan Memilih. Ubah / Hapus dari daftar di kanan nama.'],
                [MonitoringPage::class, 'Monitoring: pantau semua RT', ''],
                [VerificationDesk::class, 'Tutup, tetapkan terpilih, berita acara, Publish', ''],
            ],
            default => [],
        };

        return collect($steps)
            ->filter(fn (array $step): bool => $step[0]::canAccess())
            ->map(fn (array $step): array => ['label' => $step[1], 'detail' => $step[2], 'url' => $step[0]::getUrl()])
            ->values()
            ->all();
    }
}
