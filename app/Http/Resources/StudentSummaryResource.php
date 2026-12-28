<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Row of the student directory (one grade_students enrollment). */
class StudentSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $class = $this->gradeClass;

        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'student_number' => $this->student_number,
            'special_case' => $this->special_case,
            'class' => ['id' => $class->id, 'name' => $class->name, 'grade_level' => $class->grade_level],
            'academic_year' => $class->academicYear?->name ?? $class->academic_year,
            'teacher' => $class->teacher?->name,
        ];
    }
}
