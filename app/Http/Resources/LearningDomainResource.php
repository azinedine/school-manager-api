<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LearningDomainResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'institution_id' => $this->institution_id,
            'subject_id' => $this->subject_id,
            'level_id' => $this->level_id,
            'subject' => $this->whenLoaded('subject', fn () => [
                'id' => $this->subject->id,
                'name' => $this->subject->name,
                'name_ar' => $this->subject->name_ar,
            ]),
            'level' => $this->whenLoaded('level', fn () => [
                'id' => $this->level->id,
                'name' => $this->level->name,
                'name_ar' => $this->level->name_ar,
            ]),
            'name' => $this->name,
            'name_ar' => $this->name_ar,
            'description' => $this->description,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'competencies' => CompetencyResource::collection($this->whenLoaded('competencies')),
        ];
    }
}
