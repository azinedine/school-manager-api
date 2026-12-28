<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentDocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'grade_student_id' => $this->grade_student_id,
            'type' => $this->type,
            'title' => $this->title,
            'original_name' => $this->original_name,
            'mime' => $this->mime,
            'size' => $this->size,
            'uploaded_by' => $this->relationLoaded('uploader') ? $this->uploader?->name : null,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
