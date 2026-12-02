<?php

namespace App\Console\Commands;

use App\Models\Election;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;

/**
 * Perbaikan sekali jalan bila migrasi pemilihan mandiri menempelkan RT dan kolom data pemilih
 * ke pemilihan yang salah: pindahkan semuanya ke pemilihan yang benar lalu jadikan aktif.
 */
#[Signature('pemilihan:pindah-rt')]
#[Description('Pindahkan RT/kelompok (beserta pemilihnya) dan kolom data pemilih dari satu pemilihan ke pemilihan lain')]
class MoveGroupsToElection extends Command
{
    public function handle(): int
    {
        $options = Election::query()
            ->withCount('units')
            ->latest('id')
            ->get()
            ->mapWithKeys(fn (Election $election): array => [$election->id => "{$election->name} ({$election->units_count} RT)"])
            ->all();

        if (count($options) < 2) {
            $this->error('Perlu minimal dua pemilihan.');

            return self::FAILURE;
        }

        $from = (int) select('Pindahkan RT DARI pemilihan', $options);
        $to = (int) select('KE pemilihan', array_diff_key($options, [$from => true]));

        if (! confirm("Pindahkan dari \"{$options[$from]}\" ke \"{$options[$to]}\" lalu jadikan aktif?")) {
            return self::FAILURE;
        }

        DB::transaction(function () use ($from, $to): void {
            $units = DB::table('units')->where('election_id', $from)->update(['election_id' => $to]);
            $fields = DB::table('voter_fields')->where('election_id', $from)->update(['election_id' => $to]);
            DB::table('elections')->update(['is_active' => false]);
            DB::table('elections')->where('id', $to)->update(['is_active' => true]);

            $this->info("Selesai: {$units} RT dan {$fields} kolom dipindah; pemilihan tujuan sekarang aktif.");
        });

        return self::SUCCESS;
    }
}
