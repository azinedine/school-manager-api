<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AcademicYearTransitionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'institution_id' => $this->institution_id,
            'from_year' => new AcademicYearResource($this->whenLoaded('fromYear')),
            'to_year' => new AcademicYearResource($this->whenLoaded('toYear')),
            'performed_by' => $this->whenLoaded('performer', fn () => [
                'id' => $this->performer?->id,
                'name' => $this->performer?->name,
            ]),
            'summary' => $this->summary,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
