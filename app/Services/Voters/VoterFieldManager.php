<?php

namespace App\Services\Voters;

use App\Enums\VoterFieldType;
use App\Models\Election;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voter;
use App\Models\VoterField;
use App\Services\AuditLogger;
use App\Services\Voting\VotingException;
use Illuminate\Support\Collection;

/**
 * Tambah/hapus kolom tambahan data pemilih dan merapikan nilainya. Kolom bawaan tidak bisa dihapus (cukup dimatikan).
 */
class VoterFieldManager
{
    public function __construct(
        private VoterRegistry $registry,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array{label: string, type: VoterFieldType|string, options?: ?array<int, string>, is_required?: bool, show_on_desk?: bool, is_active?: bool}  $data
     */
    public function create(Election $election, array $data, User $actor): VoterField
    {
        abort_unless($actor->isSuperAdmin(), 403);

        $field = new VoterField([
            ...$data,
            'options' => $this->cleanOptions($data['options'] ?? null),
            'sort' => ((int) $election->voterFields()->max('sort')) + 1,
        ]);
        $field->forceFill(['election_id' => $election->id, 'key' => VoterField::keyFromLabel($election, $data['label']), 'is_builtin' => false])->save();

        $this->audit->log('voter_field.created', $field, $election, meta: $field->only(['key', 'label', 'type', 'is_required']), actor: $actor);

        return $field;
    }

    /**
     * Menghapus kolom tambahan beserta isinya di semua pemilih. Tidak saat pemilihan berlangsung (daftar sedang dipakai).
     */
    public function delete(VoterField $field, User $actor): void
    {
        abort_unless($actor->isSuperAdmin(), 403);

        if ($field->is_builtin) {
            throw VotingException::invalidState('Kolom bawaan tidak bisa dihapus. Matikan saja bila tidak dipakai.');
        }

        if ($this->registry->liveResmiElection($field->election) !== null) {
            throw VotingException::invalidState('Pemilihan sedang berlangsung: kolom tidak bisa dihapus sekarang. Matikan saja bila perlu disembunyikan.');
        }

        $cleared = 0;

        Voter::query()->whereNotNull('extra_data')->whereIn('unit_id', Unit::query()->where('election_id', $field->election_id)->select('id'))->chunkById(500, function (Collection $voters) use ($field, &$cleared): void {
            foreach ($voters as $voter) {
                if (array_key_exists($field->key, $voter->extra_data ?? [])) {
                    $extra = $voter->extra_data;
                    unset($extra[$field->key]);
                    $voter->forceFill(['extra_data' => $extra === [] ? null : $extra])->saveQuietly();
                    $cleared++;
                }
            }
        });

        $this->audit->log('voter_field.deleted', meta: [...$field->only(['key', 'label']), 'values_cleared' => $cleared], actor: $actor);
        $field->delete();
    }

    /**
     * @param  array<int, mixed>|null  $options
     * @return array<int, string>|null
     */
    public function cleanOptions(?array $options): ?array
    {
        $clean = collect($options ?? [])->map(fn ($option): string => trim((string) $option))->filter()->unique()->values()->all();

        return $clean === [] ? null : $clean;
    }
}
