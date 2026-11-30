<?php

namespace App\Services\Voting;

use App\Enums\ElectionMode;
use App\Models\Election;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Pemilihan aktif (keputusan pemilik 2026-11-30): hanya satu, dipakai hari-H (halaman publik, Meja Izin, bilik,
 * Admin RT). Mengaktifkan satu otomatis menonaktifkan yang lain; yang sedang berlangsung tidak bisa diganti.
 */
class ElectionActivator
{
    public function __construct(private AuditLogger $audit) {}

    public function activate(Election $election, User $actor): void
    {
        abort_unless($actor->isSuperAdmin(), 403);

        if ($election->mode !== ElectionMode::Resmi) {
            throw VotingException::invalidState('Hanya pemilihan Mode Resmi yang bisa diaktifkan.');
        }

        $current = Election::active();

        if ($current !== null && ! $current->is($election) && $current->status->isLive()) {
            throw VotingException::invalidState("\"{$current->name}\" sedang berlangsung. Tutup dulu sebelum mengaktifkan pemilihan lain.");
        }

        DB::transaction(function () use ($election): void {
            Election::query()->where('is_active', true)->whereKeyNot($election->id)->update(['is_active' => false]);
            $election->forceFill(['is_active' => true])->save();
        });

        $this->audit->log('election.activated', $election, $election, meta: ['previous' => $current?->name], actor: $actor);
    }

    public function deactivate(Election $election, User $actor): void
    {
        abort_unless($actor->isSuperAdmin(), 403);

        if ($election->status->isLive()) {
            throw VotingException::invalidState('Pemilihan yang sedang berlangsung tidak bisa dinonaktifkan. Tutup dulu.');
        }

        $election->forceFill(['is_active' => false])->save();

        $this->audit->log('election.deactivated', $election, $election, actor: $actor);
    }
}
