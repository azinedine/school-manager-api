<?php

namespace App\Policies;

use App\Models\GradeStudent;
use App\Models\StudentReport;
use App\Models\User;

class StudentReportPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isManager() || $user->isTeacher();
    }

    public function view(User $user, StudentReport $report): bool
    {
        if ((int) $report->teacher_id === (int) $user->id) {
            return true;
        }

        return ($user->isAdmin() || $user->isManager())
            && $user->institution_id !== null
            && (int) $report->institution_id === (int) $user->institution_id;
    }

    public function createForStudent(User $user, GradeStudent $student): bool
    {
        return $user->isTeacher() && (int) $student->gradeClass->user_id === (int) $user->id;
    }

    public function update(User $user, StudentReport $report): bool
    {
        return (int) $report->teacher_id === (int) $user->id;
    }

    public function delete(User $user, StudentReport $report): bool
    {
        return (int) $report->teacher_id === (int) $user->id;
    }
}
