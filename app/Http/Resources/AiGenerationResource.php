<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AiGenerationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'feature' => $this->feature,
            'provider' => $this->provider,
            'model' => $this->model,
            'language' => $this->language,
            'input_params' => $this->input_params,
            'content' => $this->edited_content ?? $this->generated_content,
            'generated_content' => $this->generated_content,
            'edited_content' => $this->edited_content,
            'status' => $this->status,
            'is_ai_generated' => true,
            'requires_teacher_approval' => $this->status !== 'approved',
            'ai_disclaimer' => 'AI-generated draft. Review and verify against official curriculum before classroom use.',
            'prompt_tokens' => $this->prompt_tokens,
            'completion_tokens' => $this->completion_tokens,
            'approved_at' => $this->approved_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
