<?php

namespace App\Filament\Support;

use App\Enums\ElectionMode;
use App\Enums\ElectionStatus;
use App\Models\AppSetting;
use App\Models\Election;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;

/**
 * Mode kerja panel (Dadakan / Resmi) agar menu hanya berisi yang relevan.
 * Super Admin memilih sendiri (disimpan di sesi); staf pemilihan otomatis Dadakan,
 * Admin RT otomatis Resmi. Ini hanya penataan menu, bukan batas akses: hak akses
 * tetap ditentukan canAccess() tiap halaman.
 */
class Workspace
{
    public const SESSION_KEY = 'workspace_mode';

    public const ELECTION_SESSION_KEY = 'workspace_election';

    /** Grup menu Mode Dadakan untuk halaman milik pemilihan yang sedang dikerjakan. */
    public const ELECTION_MENU_GROUP = 'Pemilihan ini';

    /**
     * @return array<int, ElectionMode>
     */
    public static function allowedModes(?User $user = null): array
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        // Mode Dadakan bisa disembunyikan di Pengaturan Tampilan: panel langsung Mode Resmi tanpa pilihan mode.
        $dadakan = AppSetting::dadakanEnabled();

        if ($user->isSuperAdmin()) {
            return $dadakan ? [ElectionMode::Dadakan, ElectionMode::Resmi] : [ElectionMode::Resmi];
        }

        $modes = [];

        if ($dadakan && $user->activeElectionAssignments()->exists()) {
            $modes[] = ElectionMode::Dadakan;
        }

        if ($user->isAdminRt()) {
            $modes[] = ElectionMode::Resmi;
        }

        return $modes;
    }

    public static function current(): ?ElectionMode
    {
        $allowed = static::allowedModes();

        if (count($allowed) === 1) {
            return $allowed[0];
        }

        $chosen = ElectionMode::tryFrom((string) (session(static::SESSION_KEY) ?? request()->cookie(static::SESSION_KEY)));

        return in_array($chosen, $allowed, true) ? $chosen : null;
    }

    public static function canSwitch(): bool
    {
        return count(static::allowedModes()) > 1;
    }

    public static function choose(?ElectionMode $mode): void
    {
        session()->forget(static::ELECTION_SESSION_KEY);

        if ($mode === null) {
            session()->forget(static::SESSION_KEY);
            Cookie::queue(Cookie::forget(static::SESSION_KEY));

            return;
        }

        abort_unless(in_array($mode, static::allowedModes(), true), 403);

        session([static::SESSION_KEY => $mode->value]);
        // Diingat di browser ini agar tidak perlu memilih ulang setiap login.
        Cookie::queue(static::SESSION_KEY, $mode->value, 60 * 24 * 365);
    }

    /**
     * Pemilihan yang boleh dilihat pengguna pada mode kerja ini (belum dibatalkan/diarsipkan), terbaru dulu.
     * Super Admin: semua; staf: yang ditugaskan (Dadakan); Admin RT: semua pemilihan Resmi.
     *
     * @return Collection<int, Election>
     */
    public static function elections(?User $user = null): Collection
    {
        $user ??= auth()->user();
        $mode = static::current();

        if (! $user instanceof User || $mode === null) {
            return collect();
        }

        return Election::query()
            ->where('mode', $mode)
            ->whereNotIn('status', [ElectionStatus::Cancelled, ElectionStatus::Archived])
            ->when(! $user->isSuperAdmin() && $mode === ElectionMode::Dadakan, fn (Builder $query) => $query
                ->whereHas('staff', fn (Builder $staff) => $staff->where('user_id', $user->id)))
            ->latest('id')
            ->get();
    }

    /**
     * Pemilihan yang sedang dikerjakan: semua menu (Calon, Meja Pintu, Ruang Kendali, Hasil) mengikuti
     * pemilihan ini. Super Admin memilih sendiri di Beranda; staf yang hanya punya satu pemilihan langsung
     * masuk ke pemilihan itu. Ini hanya fokus tampilan, bukan status pemilihan dan bukan batas akses.
     */
    public static function election(): ?Election
    {
        $user = auth()->user();

        // Admin RT tidak memilih: selalu pemilihan pemilik RT-nya.
        if ($user instanceof User && ! $user->isSuperAdmin() && static::current() === ElectionMode::Resmi && $user->unit?->election !== null) {
            return $user->unit->election;
        }

        $elections = static::elections();
        $chosen = session(static::ELECTION_SESSION_KEY);
        $focused = $chosen === null ? null : $elections->firstWhere('public_id', $chosen);

        if ($focused !== null || ! $user instanceof User || $user->isSuperAdmin()) {
            return $focused;
        }

        return $elections->count() === 1 ? $elections->first() : null;
    }

    /**
     * Pemilihan Resmi yang datanya sedang diatur (RT/kelompok, pemilih, kolom). Admin RT: pemilihan pemilik RT-nya.
     * Super Admin: pemilihan yang dimasuki, atau pemilihan aktif.
     */
    public static function managedElection(): ?Election
    {
        $user = auth()->user();

        if ($user instanceof User && ! $user->isSuperAdmin() && $user->unit?->election_id !== null) {
            return $user->unit->election;
        }

        $focused = static::current() === ElectionMode::Resmi ? static::election() : null;

        return $focused ?? Election::active();
    }

    /**
     * Pemilihan Resmi untuk halaman hari H (Meja Izin, Perangkat, Monitoring, Koreksi, dll.): pemilihan yang dimasuki
     * (Admin RT: pemilihan RT-nya; bila belum masuk: pemilihan aktif), hanya bila statusnya salah satu $statuses.
     *
     * @param  array<int, ElectionStatus>  $statuses
     */
    public static function resmiElectionIn(array $statuses): ?Election
    {
        $election = static::managedElection();

        return $election !== null && $election->mode === ElectionMode::Resmi && in_array($election->status, $statuses, true)
            ? $election
            : null;
    }

    /**
     * Sebutan kelompok (RT/Fakultas/Kelas) pemilihan yang sedang dikerjakan.
     */
    public static function groupLabel(): string
    {
        return static::managedElection()?->groupLabel() ?? 'RT';
    }

    /**
     * Batasi daftar pemilihan: pemilihan Resmi hanya yang dimasuki (Admin RT: pemilihan RT-nya), agar data
     * pemilihan lain tidak ikut tampil.
     *
     * @param  Builder<Election>  $query
     * @return Builder<Election>
     */
    public static function limitResmiToManaged(Builder $query): Builder
    {
        $managedId = static::managedElection()?->id ?? 0;

        return $query->where(fn (Builder $scoped): Builder => $scoped
            ->where('mode', '!=', ElectionMode::Resmi)
            ->orWhere('id', $managedId));
    }

    /**
     * Pilihan pemilihan baru perlu dibuat lewat Beranda bila ada lebih dari satu (atau pengguna Super Admin).
     */
    public static function canChooseElection(): bool
    {
        $user = auth()->user();

        return $user instanceof User && ($user->isSuperAdmin() || static::elections()->count() > 1);
    }

    public static function chooseElection(?Election $election): void
    {
        if ($election === null) {
            session()->forget(static::ELECTION_SESSION_KEY);

            return;
        }

        abort_unless(static::elections()->contains(fn (Election $visible): bool => $visible->is($election)), 403);

        session([static::ELECTION_SESSION_KEY => $election->public_id]);
    }

    /**
     * Pemilihan lain (bukan yang sedang dikerjakan) yang sedang berlangsung, untuk peringatan.
     */
    public static function otherLiveElection(?Election $except = null): ?Election
    {
        return static::elections()->first(fn (Election $election): bool => $election->status->isLive() && ! $election->is($except));
    }

    /**
     * Menu milik satu pemilihan (Calon, Meja Pintu, Ruang Kendali, Hasil): di Mode Dadakan baru tampil
     * setelah masuk ke sebuah pemilihan, agar menu kiri tidak mencampur pemilihan.
     */
    public static function showsInElection(ElectionMode ...$modes): bool
    {
        return static::shows(...$modes) && static::election() !== null;
    }

    /**
     * Menu hasil (Layar Hasil, Verifikasi): di Mode Dadakan baru tampil setelah pemilihan yang dikerjakan ditutup,
     * agar tidak ada menu yang hanya berisi "belum bisa".
     */
    public static function showsResultsMenu(): bool
    {
        if (! static::showsInElection()) {
            return false;
        }

        return static::current() !== ElectionMode::Dadakan || (static::election()?->status->allowsResults() ?? false);
    }

    /**
     * Menu tampil hanya bila mode kerja sekarang termasuk salah satu mode ini
     * (tanpa argumen: tampil bila sudah ada mode terpilih).
     */
    public static function shows(ElectionMode ...$modes): bool
    {
        $current = static::current();

        return $current !== null && ($modes === [] || in_array($current, $modes, true));
    }
}
