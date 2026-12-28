<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentNoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'grade_student_id' => $this->grade_student_id,
            'category' => $this->category,
            'content' => $this->content,
            'noted_on' => $this->noted_on?->toDateString(),
            'author' => $this->relationLoaded('author') ? ['id' => $this->author?->id, 'name' => $this->author?->name] : null,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
