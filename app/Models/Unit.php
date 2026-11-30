<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'sort'])]
class Unit extends Model
{
    use HasFactory;

    /**
     * Hanya RT/kelompok milik pemilihan ini (tanpa pemilihan: kosong).
     *
     * @param  Builder<Unit>  $query
     * @return Builder<Unit>
     */
    public function scopeOfElection(Builder $query, ?Election $election): Builder
    {
        return $query->where('election_id', $election?->id ?? 0);
    }

    /**
     * Pemilihan pemilik RT/kelompok ini.
     *
     * @return BelongsTo<Election, $this>
     */
    public function election(): BelongsTo
    {
        return $this->belongsTo(Election::class);
    }

    /**
     * @return HasMany<Voter, $this>
     */
    public function voters(): HasMany
    {
        return $this->hasMany(Voter::class);
    }
}
