<?php

namespace App\Http\Requests\Competency;

use App\Models\RemediationActivity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRemediationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $gradeClass = $this->route('gradeClass');

        return $this->user()?->can('manageForClass', [RemediationActivity::class, $gradeClass]) ?? false;
    }

    public function rules(): array
    {
        return [
            'competency_id' => ['required', 'integer', 'exists:competencies,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'activity_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'string', Rule::in(RemediationActivity::STATUSES)],
            'student_ids' => ['required', 'array', 'min:1'],
            'student_ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }
}
