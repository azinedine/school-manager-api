<?php

namespace App\Http\Requests\Competency;

use App\Models\Competency;
use App\Models\LearningDomain;
use Illuminate\Foundation\Http\FormRequest;

class StoreCompetencyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $domain = LearningDomain::find($this->input('learning_domain_id'));
        if (! $domain) {
            return false;
        }

        return $this->user()?->can('createForDomain', [Competency::class, $domain]) ?? false;
    }

    public function rules(): array
    {
        return [
            'learning_domain_id' => ['required', 'integer', 'exists:learning_domains,id'],
            'code' => ['nullable', 'string', 'max:40'],
            'title' => ['required', 'string', 'max:255'],
            'title_ar' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
