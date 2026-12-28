<?php

namespace App\Policies;

use App\Models\GradeStudent;
use App\Models\User;

/**
 * Strict parent-child access policy:
 *  - User must have role = 'parent'
 *  - Student (or an enrollment in the student's year chain) must be explicitly linked
 *    in parent_student_links to this parent user.
 */
class ParentChildPolicy
{
    public function accessChild(User $user, GradeStudent $student): bool
    {
        if (! $user->isParent()) {
            return false;
        }

        $linkedIds = $user->linkedChildren()->pluck('grade_students.id');
        if ($linkedIds->contains($student->id)) {
            return true;
        }

        $cur = $student;
        for ($i = 0; $i < 25 && $cur->previous_grade_student_id; $i++) {
            if ($linkedIds->contains($cur->previous_grade_student_id)) {
                return true;
            }
            $cur = GradeStudent::find($cur->previous_grade_student_id);
            if (! $cur) {
                break;
            }
        }

        return false;
    }
}
