<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RemediationActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'grade_class_id' => $this->grade_class_id,
            'competency_id' => $this->competency_id,
            'title' => $this->title,
            'description' => $this->description,
            'activity_date' => $this->activity_date?->toDateString(),
            'status' => $this->status,
            'competency' => $this->whenLoaded('competency', fn () => [
                'id' => $this->competency->id,
                'code' => $this->competency->code,
                'title' => $this->competency->title,
                'title_ar' => $this->competency->title_ar,
            ]),
            'teacher' => $this->whenLoaded('teacher', fn () => $this->teacher?->name),
            'students' => $this->whenLoaded('students', fn () => $this->students->map(fn ($s) => [
                'id' => $s->id,
                'grade_student_id' => $s->grade_student_id,
                'student_name' => $s->student ? "{$s->student->last_name} {$s->student->first_name}" : null,
                'student_number' => $s->student?->student_number,
                'initial_level' => $s->initial_level,
                'post_level' => $s->post_level,
                'notes' => $s->notes,
                'completed' => $s->completed,
            ])),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
