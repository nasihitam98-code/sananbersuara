<?php

namespace App\Services\Voting;

use App\Models\Candidate;
use App\Models\Election;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voter;
use App\Services\AuditLogger;
use App\Services\CandidatePhotoProcessor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Hapus satu pemilihan beserta semua datanya (keputusan pemilik 2026-11-30): surat suara, calon + foto, suara, izin,
 * perangkat, berita acara, RT/kelompok, pemilih, dan kolom data pemilihnya. Akun Admin RT dinonaktifkan (dilepas dari
 * RT-nya) agar bisa dipakai lagi. Tidak bisa saat pemilihan berlangsung.
 */
class ElectionPurger
{
    public function __construct(
        private AuditLogger $audit,
        private CandidatePhotoProcessor $photos,
    ) {}

    /**
     * @return array{units: int, voters: int, accounts: int}
     */
    public function purge(Election $election, User $actor): array
    {
        abort_unless($actor->isSuperAdmin(), 403);

        if ($election->status->isLive()) {
            throw VotingException::invalidState('Pemilihan yang sedang berlangsung tidak bisa dihapus. Tutup dulu.');
        }

        Candidate::query()
            ->whereHas('ballot', fn (Builder $ballot): Builder => $ballot->where('election_id', $election->id))
            ->where(fn (Builder $query): Builder => $query->whereNotNull('photo_key')->orWhereNotNull('running_mate_photo_key'))
            ->get()
            ->each(fn (Candidate $candidate) => $this->photos->removeAll($candidate));

        $snapshot = $election->only(['name', 'mode', 'status']);

        $counts = DB::transaction(function () use ($election): array {
            $unitIds = Unit::query()->where('election_id', $election->id)->pluck('id');

            // Surat suara, calon, suara, izin, perangkat, dll. ikut terhapus lewat relasi pemilihan.
            $election->delete();

            $voters = Voter::query()->whereIn('unit_id', $unitIds)->delete();
            $accounts = User::query()->whereIn('unit_id', $unitIds)->update(['unit_id' => null, 'is_active' => false]);
            $units = Unit::query()->whereIn('id', $unitIds)->delete();

            return ['units' => $units, 'voters' => $voters, 'accounts' => $accounts];
        });

        $this->audit->log('election.purged', meta: [...$snapshot, ...$counts], actor: $actor);

        return $counts;
    }
}
