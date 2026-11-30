<?php

namespace App\Models;

use App\Enums\VoterFieldType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Kolom data pemilih yang diatur Super Admin. Kolom bawaan (alamat, jenis kelamin, tanggal lahir, NIK, no. HP) disimpan di
 * kolom tabel voters sendiri dan hanya bisa dimatikan/diganti namanya; kolom tambahan disimpan di voters.extra_data[key].
 */
#[Fillable(['label', 'type', 'options', 'is_active', 'is_required', 'show_on_desk', 'sort'])]
class VoterField extends Model
{
    /** Nama kolom bawaan di file import/template (sudah dipakai sejak awal). */
    public const BUILTIN_HEADERS = [
        'address' => 'alamat',
        'gender' => 'jenis_kelamin',
        'birth_date' => 'tanggal_lahir',
        'nik' => 'nik',
        'phone' => 'no_hp',
    ];

    /** Kolom bawaan setiap pemilihan Resmi baru, berurutan. */
    public const BUILTINS = [
        ['key' => 'address', 'label' => 'Alamat', 'type' => 'text', 'show_on_desk' => true],
        ['key' => 'gender', 'label' => 'Jenis kelamin', 'type' => 'select', 'show_on_desk' => false],
        ['key' => 'birth_date', 'label' => 'Tanggal lahir', 'type' => 'date', 'show_on_desk' => false],
        ['key' => 'nik', 'label' => 'NIK', 'type' => 'text', 'show_on_desk' => false],
        ['key' => 'phone', 'label' => 'No. HP', 'type' => 'text', 'show_on_desk' => false],
    ];

    /** Nama kolom yang tidak boleh dipakai kolom tambahan (kolom tetap + kolom bawaan). */
    public const RESERVED_KEYS = ['nama', 'name', 'rt', 'unit', 'no', 'id', 'alamat', 'jenis_kelamin', 'tanggal_lahir', 'nik', 'no_hp', 'address', 'gender', 'birth_date', 'phone'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => VoterFieldType::class,
            'options' => 'array',
            'is_builtin' => 'boolean',
            'is_active' => 'boolean',
            'is_required' => 'boolean',
            'show_on_desk' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /**
     * @param  Builder<VoterField>  $query
     * @return Builder<VoterField>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort')->orderBy('id');
    }

    /**
     * @return BelongsTo<Election, $this>
     */
    public function election(): BelongsTo
    {
        return $this->belongsTo(Election::class);
    }

    /**
     * Kolom aktif sebuah pemilihan, berurutan (kosong bila belum ada pemilihan).
     *
     * @return Collection<int, VoterField>
     */
    public static function activeFields(?Election $election): Collection
    {
        return $election === null ? new Collection : static::query()->where('election_id', $election->id)->active()->get();
    }

    public static function seedBuiltins(Election $election): void
    {
        foreach (self::BUILTINS as $index => $builtin) {
            $field = new static([...$builtin, 'is_active' => true, 'is_required' => false, 'sort' => $index + 1]);
            $field->forceFill(['election_id' => $election->id, 'key' => $builtin['key'], 'is_builtin' => true])->save();
        }
    }

    /**
     * Kunci kolom tambahan dari namanya, mis. "Program Studi" menjadi "program_studi"; dibuat unik dalam pemilihan itu.
     */
    public static function keyFromLabel(Election $election, string $label): string
    {
        $base = Str::of(Str::ascii($label))->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->limit(50, '')->toString() ?: 'kolom';

        if (in_array($base, self::RESERVED_KEYS, true)) {
            $base .= '_lain';
        }

        $key = $base;
        $suffix = 2;

        while (static::query()->where('election_id', $election->id)->where('key', $key)->exists()) {
            $key = $base.'_'.$suffix++;
        }

        return $key;
    }

    public function isCustom(): bool
    {
        return ! $this->is_builtin;
    }

    /**
     * Judul kolom di file import/template Excel.
     */
    public function importHeader(): string
    {
        return self::BUILTIN_HEADERS[$this->key] ?? $this->key;
    }

    /**
     * Pilihan untuk kolom jenis Pilihan.
     *
     * @return array<string, string>
     */
    public function choices(): array
    {
        if ($this->key === 'gender') {
            return ['L' => 'Laki-laki', 'P' => 'Perempuan'];
        }

        return collect($this->options ?? [])->filter(fn ($option): bool => filled($option))->mapWithKeys(fn ($option): array => [(string) $option => (string) $option])->all();
    }

    /**
     * Nilai kolom ini untuk satu pemilih, siap ditampilkan (null bila kosong).
     */
    public function displayValue(Voter $voter): ?string
    {
        $value = match ($this->key) {
            'nik' => $voter->nik_last4 === null ? null : $voter->maskedNik(),
            'gender' => $this->choices()[$voter->gender] ?? null,
            'birth_date' => $voter->birth_date?->format('d-m-Y'),
            'address', 'phone' => $voter->{$this->key},
            default => $voter->extraValue($this->key),
        };

        if ($this->isCustom() && $this->type === VoterFieldType::Date && filled($value)) {
            $value = Carbon::parse((string) $value)->format('d-m-Y');
        }

        return filled($value) ? (string) $value : null;
    }
}
