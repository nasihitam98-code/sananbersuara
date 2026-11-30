<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VoterField;

/**
 * Kolom data pemilih hanya diatur Super Admin. Kolom bawaan tidak bisa dihapus (cukup dimatikan).
 */
class VoterFieldPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function view(User $user, VoterField $model): bool
    {
        return $user->isSuperAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function update(User $user, VoterField $model): bool
    {
        return $user->isSuperAdmin();
    }

    public function delete(User $user, VoterField $model): bool
    {
        return $user->isSuperAdmin() && $model->isCustom();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function reorder(User $user): bool
    {
        return $user->isSuperAdmin();
    }
}
