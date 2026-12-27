<?php

namespace App\Http\Requests\AcademicYear;

use App\Services\AcademicYearTransitionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ExecuteTransitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('transition', $this->route('academicYear')) ?? false;
    }

    public function rules(): array
    {
        $action = ['string', Rule::in(AcademicYearTransitionService::ACTIONS)];
        $target = ['nullable', 'array'];

        return [
            'to_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            // Explicit confirmation required by the confirmation screen.
            'confirm' => ['required', 'accepted'],
            'activate_target' => ['sometimes', 'boolean'],
            'close_source' => ['sometimes', 'boolean'],

            'classes' => ['required', 'array', 'min:1'],
            'classes.*.class_id' => ['required', 'uuid', 'distinct', 'exists:grade_classes,id'],
            'classes.*.default_action' => ['sometimes', ...$action],

            'classes.*.promote_target' => $target,
            'classes.*.promote_target.class_id' => ['nullable', 'uuid', 'exists:grade_classes,id'],
            'classes.*.promote_target.name' => ['nullable', 'string', 'max:100'],
            'classes.*.promote_target.grade_level' => ['nullable', 'string', 'max:100'],
            'classes.*.repeat_target' => $target,
            'classes.*.repeat_target.class_id' => ['nullable', 'uuid', 'exists:grade_classes,id'],
            'classes.*.repeat_target.name' => ['nullable', 'string', 'max:100'],
            'classes.*.repeat_target.grade_level' => ['nullable', 'string', 'max:100'],

            // Individual exceptions to the bulk action
            'classes.*.exceptions' => ['sometimes', 'array'],
            'classes.*.exceptions.*.student_id' => ['required', 'uuid', 'distinct'],
            'classes.*.exceptions.*.action' => ['required', ...$action],
            'classes.*.exceptions.*.note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
