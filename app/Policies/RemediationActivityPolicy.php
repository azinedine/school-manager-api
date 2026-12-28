<?php

namespace App\Policies;

use App\Models\GradeClass;
use App\Models\RemediationActivity;
use App\Models\User;

class RemediationActivityPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function viewForClass(User $user, GradeClass $gradeClass): bool
    {
        if ((int) $gradeClass->user_id === (int) $user->id) {
            return true;
        }
        if (($user->isAdmin() || $user->isManager()) && $user->institution_id !== null) {
            return (int) $gradeClass->teacher?->institution_id === (int) $user->institution_id;
        }

        return false;
    }

    public function manageForClass(User $user, GradeClass $gradeClass): bool
    {
        return $this->viewForClass($user, $gradeClass);
    }

    public function update(User $user, RemediationActivity $activity): bool
    {
        return $this->manageForClass($user, $activity->gradeClass);
    }
}
