<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompetencyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'learning_domain_id' => $this->learning_domain_id,
            'code' => $this->code,
            'title' => $this->title,
            'title_ar' => $this->title_ar,
            'description' => $this->description,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'learning_domain' => $this->whenLoaded('learningDomain', fn () => [
                'id' => $this->learningDomain->id,
                'name' => $this->learningDomain->name,
                'name_ar' => $this->learningDomain->name_ar,
                'subject' => $this->learningDomain->relationLoaded('subject') ? $this->learningDomain->subject : null,
                'level' => $this->learningDomain->relationLoaded('level') ? $this->learningDomain->level : null,
            ]),
            'objectives' => $this->whenLoaded('objectives', fn () => $this->objectives->map(fn ($o) => [
                'id' => $o->id,
                'title' => $o->title,
                'title_ar' => $o->title_ar,
                'sort_order' => $o->sort_order,
            ])),
            'criteria' => $this->whenLoaded('criteria', fn () => $this->criteria->map(fn ($c) => [
                'id' => $c->id,
                'competency_objective_id' => $c->competency_objective_id,
                'title' => $c->title,
                'title_ar' => $c->title_ar,
                'sort_order' => $c->sort_order,
            ])),
        ];
    }
}
