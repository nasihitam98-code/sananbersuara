<?php

namespace Database\Factories;

use App\Enums\ElectionMode;
use App\Enums\ElectionStatus;
use App\Models\Election;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Election>
 */
class ElectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Penjaringan Calon RW '.fake()->year(),
            'mode' => ElectionMode::Dadakan,
            'settings' => null,
        ];
    }

    /**
     * Pemilihan Resmi pertama di tes memiliki RT bawaan dari seeder dan menjadi pemilihan aktif (seperti data lama
     * yang dipindah migrasi ke pemilihan Resmi terbaru).
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Election $election): void {
            if ($election->mode !== ElectionMode::Resmi) {
                return;
            }

            Unit::query()->whereNull('election_id')->update(['election_id' => $election->id]);

            if (! Election::query()->where('is_active', true)->exists()) {
                $election->forceFill(['is_active' => true])->save();
            }
        });
    }

    public function status(ElectionStatus $status): static
    {
        return $this->afterMaking(function (Election $election) use ($status): void {
            $election->status = $status;
        });
    }
}
