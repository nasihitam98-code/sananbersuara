<?php

namespace App\Policies;

use App\Enums\ElectionMode;
use App\Models\Election;
use App\Models\User;

/**
 * Konfigurasi pemilihan hanya oleh Super Admin. Perubahan setelah pemilihan dimulai
 * dibatasi oleh status (lihat ElectionStatus::allowsConfigurationChanges()).
 */
class ElectionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function view(User $user, Election $model): bool
    {
        return $user->isSuperAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function update(User $user, Election $model): bool
    {
        return $user->isSuperAdmin() && $this->configurable($model);
    }

    /**
     * Hapus biasa (Mode Dadakan). Pemilihan Resmi dihapus lewat purge() agar RT/kelompok dan pemilihnya ikut terhapus.
     */
    public function delete(User $user, Election $model): bool
    {
        return $user->isSuperAdmin() && $model->mode !== ElectionMode::Resmi && $this->configurable($model) && $this->deletable($model);
    }

    /**
     * Hapus pemilihan Resmi beserta semua datanya, kapan pun kecuali saat berlangsung.
     */
    public function purge(User $user, Election $model): bool
    {
        return $user->isSuperAdmin() && $model->mode === ElectionMode::Resmi && ! $model->status->isLive();
    }

    /**
     * Jadikan pemilihan aktif / nonaktifkan.
     */
    public function activate(User $user, Election $model): bool
    {
        return $user->isSuperAdmin() && $model->mode === ElectionMode::Resmi;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function configurable(Election $election): bool
    {
        return $election->status->allowsConfigurationChanges();
    }

    /**
     * Pemilihan yang sudah pernah dimulai tidak bisa dihapus (pakai Batalkan).
     */
    private function deletable(Election $election): bool
    {
        return $election->started_at === null;
    }
}
