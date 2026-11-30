<?php

namespace App\Services\Voting;

use App\Enums\ElectionMode;
use App\Models\Election;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voter;
use App\Models\VoterField;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Salin dari pemilihan lain" (keputusan pemilik 2026-11-30): RT/kelompok dan kolom data pemilih disalin ke pemilihan
 * yang sedang disiapkan; data pemilih dan akun Admin RT bisa ikut. Kelompok yang kodenya sudah ada dipakai, tidak dibuat
 * dobel. Akun Admin RT dipindah ke kelompok salinannya sehingga langsung bekerja di pemilihan baru.
 */
class ElectionCopier
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @return array{units: int, fields: int, voters: int, accounts: int}
     */
    public function copy(Election $source, Election $target, User $actor, bool $withVoters = false, bool $moveAccounts = false): array
    {
        abort_unless($actor->isSuperAdmin(), 403);

        if ($source->is($target)) {
            throw VotingException::invalidState('Pilih pemilihan lain sebagai sumber.');
        }

        if ($source->mode !== ElectionMode::Resmi || $target->mode !== ElectionMode::Resmi) {
            throw VotingException::invalidState('Hanya pemilihan Mode Resmi yang punya daftar kelompok untuk disalin.');
        }

        if (! $target->status->allowsConfigurationChanges()) {
            throw VotingException::invalidState('Pemilihan tujuan sudah tidak bisa diubah (bukan Draf/Siap).');
        }

        if ($moveAccounts && $source->status->isLive()) {
            throw VotingException::invalidState("\"{$source->name}\" sedang berlangsung: akun Admin RT-nya tidak bisa dipindah sekarang.");
        }

        $counts = DB::transaction(function () use ($source, $target, $actor, $withVoters, $moveAccounts): array {
            $unitMap = $this->copyUnits($source, $target);
            $fields = $this->copyFields($source, $target);
            $voters = $withVoters ? $this->copyVoters($unitMap, $target, $actor) : 0;
            $accounts = 0;

            if ($moveAccounts) {
                foreach ($unitMap as $sourceUnitId => $targetUnitId) {
                    $accounts += User::query()->where('unit_id', $sourceUnitId)->update(['unit_id' => $targetUnitId]);
                }
            }

            return ['units' => $unitMap->count(), 'fields' => $fields, 'voters' => $voters, 'accounts' => $accounts];
        });

        $this->audit->log('election.copied', $target, $target, meta: ['source' => $source->name, ...$counts], actor: $actor);

        return $counts;
    }

    /**
     * @return Collection<int, int> id kelompok sumber => id kelompok tujuan
     */
    private function copyUnits(Election $source, Election $target): Collection
    {
        return Unit::query()->ofElection($source)->orderBy('sort')->get()->mapWithKeys(function (Unit $unit) use ($target): array {
            $copy = $target->units()->firstOrCreate(['code' => $unit->code], ['name' => $unit->name, 'sort' => $unit->sort]);

            return [$unit->id => $copy->id];
        });
    }

    private function copyFields(Election $source, Election $target): int
    {
        $copied = 0;

        foreach (VoterField::query()->where('election_id', $source->id)->get() as $field) {
            $copy = $target->voterFields()->firstOrNew(['key' => $field->key]);
            $copy->forceFill([
                'key' => $field->key,
                ...$field->only(['label', 'type', 'options', 'is_builtin', 'is_active', 'is_required', 'show_on_desk', 'sort']),
            ])->save();
            $copied++;
        }

        return $copied;
    }

    /**
     * Pemilih yang NIK-nya (atau nama + tanggal lahir) sudah ada di pemilihan tujuan dilewati agar tidak dobel.
     *
     * @param  Collection<int, int>  $unitMap
     */
    private function copyVoters(Collection $unitMap, Election $target, User $actor): int
    {
        $targetUnitIds = Unit::query()->ofElection($target)->pluck('id');
        $copied = 0;

        Voter::query()->whereIn('unit_id', $unitMap->keys())->chunkById(500, function (Collection $voters) use ($unitMap, $targetUnitIds, $actor, &$copied): void {
            foreach ($voters as $voter) {
                $exists = Voter::query()
                    ->whereIn('unit_id', $targetUnitIds)
                    ->where(fn ($query) => $voter->nik_hash !== null
                        ? $query->where('nik_hash', $voter->nik_hash)
                        : $query->where('name_search', $voter->name_search)->where('birth_date', $voter->birth_date))
                    ->exists();

                if ($exists) {
                    continue;
                }

                (new Voter)->forceFill([
                    ...$voter->only(['name', 'address', 'gender', 'birth_date', 'nik_hash', 'nik_last4', 'phone', 'extra_data', 'is_active', 'inactive_reason']),
                    'unit_id' => $unitMap[$voter->unit_id],
                    'created_by' => $actor->id,
                ])->save();
                $copied++;
            }
        });

        return $copied;
    }
}
