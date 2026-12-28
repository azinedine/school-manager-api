<?php

namespace App\Http\Requests\Competency;

use App\Models\StudentCompetencyEvaluation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRemediationProgressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('remediationActivity')) ?? false;
    }

    public function rules(): array
    {
        return [
            'post_level' => ['nullable', 'string', Rule::in(StudentCompetencyEvaluation::LEVELS)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'completed' => ['sometimes', 'boolean'],
            'term' => ['nullable', 'integer', 'in:1,2,3'],
        ];
    }
}
