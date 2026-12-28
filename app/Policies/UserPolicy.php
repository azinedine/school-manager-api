<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return null;
    }

    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    public function view(User $user, User $model): bool
    {
        if ($user->id === $model->id) {
            return true;
        }

        return ($user->isAdmin() || $user->isManager())
            && $user->institution_id !== null
            && (int) $user->institution_id === (int) $model->institution_id;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    public function update(User $user, User $model): bool
    {
        if ($user->id === $model->id) {
            return true;
        }

        if ($user->isAdmin()) {
            return $user->institution_id !== null
                && (int) $user->institution_id === (int) $model->institution_id
                && ! $model->isSuperAdmin()
                && ! $model->isAdmin();
        }

        if ($user->isManager()) {
            return $user->institution_id !== null
                && (int) $user->institution_id === (int) $model->institution_id
                && ! $model->isSuperAdmin()
                && ! $model->isAdmin()
                && ! $model->isManager();
        }

        return false;
    }

    public function delete(User $user, User $model): bool
    {
        // Users cannot delete themselves
        if ($user->id === $model->id) {
            return false;
        }

        if ($user->isAdmin()) {
            return $user->institution_id !== null
                && (int) $user->institution_id === (int) $model->institution_id
                && ! $model->isSuperAdmin()
                && ! $model->isAdmin();
        }

        if ($user->isManager()) {
            return $user->institution_id !== null
                && (int) $user->institution_id === (int) $model->institution_id
                && ! $model->isSuperAdmin()
                && ! $model->isAdmin()
                && ! $model->isManager();
        }

        return false;
    }

    public function restore(User $user, User $model): bool
    {
        return false;
    }

    public function forceDelete(User $user, User $model): bool
    {
        return false;
    }
}
