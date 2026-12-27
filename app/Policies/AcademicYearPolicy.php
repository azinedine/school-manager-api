<?php

namespace App\Policies;

use App\Models\AcademicYear;
use App\Models\User;

/**
 * Institution-level authorization for academic years.
 *  - super_admin: everything.
 *  - admin / manager: manage the years of their own institution.
 *  - teacher: read their institution's years and run the transition for their OWN classes.
 *  - others: read their institution's years.
 */
class AcademicYearPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    private function sameInstitution(User $user, AcademicYear $year): bool
    {
        return $user->institution_id !== null && (int) $user->institution_id === (int) $year->institution_id;
    }

    private function isManager(User $user): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    public function viewAny(User $user): bool
    {
        return $user->institution_id !== null;
    }

    public function view(User $user, AcademicYear $year): bool
    {
        return $this->sameInstitution($user, $year);
    }

    public function create(User $user): bool
    {
        return $this->isManager($user) && $user->institution_id !== null;
    }

    public function update(User $user, AcademicYear $year): bool
    {
        return $this->isManager($user) && $this->sameInstitution($user, $year);
    }

    public function delete(User $user, AcademicYear $year): bool
    {
        return $this->update($user, $year);
    }

    public function activate(User $user, AcademicYear $year): bool
    {
        return $this->update($user, $year);
    }

    public function close(User $user, AcademicYear $year): bool
    {
        return $this->update($user, $year);
    }

    public function archive(User $user, AcademicYear $year): bool
    {
        return $this->update($user, $year);
    }

    /** Preview/execute the year transition (teachers are limited to their own classes by the service). */
    public function transition(User $user, AcademicYear $year): bool
    {
        return ($this->isManager($user) || $user->isTeacher()) && $this->sameInstitution($user, $year);
    }
}
