<?php

namespace App\Http\Requests\Competency;

use App\Models\LearningDomain;
use Illuminate\Foundation\Http\FormRequest;

class StoreLearningDomainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', LearningDomain::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'institution_id' => [$this->user()?->isSuperAdmin() ? 'nullable' : 'prohibited', 'integer', 'exists:institutions,id'],
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'level_id' => ['required', 'integer', 'exists:levels,id'],
            'name' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
