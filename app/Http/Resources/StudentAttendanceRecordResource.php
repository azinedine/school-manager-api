<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentAttendanceRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'grade_student_id' => $this->grade_student_id,
            'term' => $this->term,
            'date' => $this->date?->toDateString(),
            'time' => $this->time,
            'type' => $this->type,
            'justified' => $this->justified,
            'justification_reason' => $this->justification_reason,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
