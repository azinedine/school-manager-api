<?php

namespace App\Policies;

use App\Models\GradeStudent;
use App\Models\User;

/**
 * Access to a student's 360 profile.
 *  - owner teacher (teacher of the class) : full access except administrative notes
 *  - admin / manager of the SAME institution as the class teacher : full access incl. administrative notes
 *  - super_admin : everything
 * Everyone else (other teachers, other institutions, students, parents): no access.
 */
class GradeStudentPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    private function isOwner(User $user, GradeStudent $student): bool
    {
        return (int) $student->gradeClass->user_id === (int) $user->id;
    }

    private function isStaffOfInstitution(User $user, GradeStudent $student): bool
    {
        if (! ($user->isAdmin() || $user->isManager()) || $user->institution_id === null) {
            return false;
        }

        return (int) $student->gradeClass->teacher?->institution_id === (int) $user->institution_id;
    }

    public function viewProfile(User $user, GradeStudent $student): bool
    {
        return $this->isOwner($user, $student) || $this->isStaffOfInstitution($user, $student);
    }

    /** Add/delete attendance, positive/negative notes and documents. */
    public function manageRecords(User $user, GradeStudent $student): bool
    {
        return $this->viewProfile($user, $student);
    }

    /** Read/write restricted administrative notes. */
    public function manageAdministrativeNotes(User $user, GradeStudent $student): bool
    {
        return $this->isStaffOfInstitution($user, $student);
    }
}
