<?php

namespace App\Http\Requests\Competency;

use App\Models\StudentCompetencyEvaluation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkEvaluateCompetencyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $gradeClass = $this->route('gradeClass');
        $user = $this->user();

        return $user && $gradeClass && ((int) $gradeClass->user_id === (int) $user->id || $user->isSuperAdmin());
    }

    public function rules(): array
    {
        return [
            'competency_id' => ['required', 'integer', 'exists:competencies,id'],
            'term' => ['required', 'integer', 'in:1,2,3'],
            'reason' => ['nullable', 'string', 'max:255'],
            'evaluations' => ['required', 'array', 'min:1'],
            'evaluations.*.grade_student_id' => ['required', 'uuid', 'distinct'],
            'evaluations.*.level' => ['required', 'string', Rule::in(StudentCompetencyEvaluation::LEVELS)],
            'evaluations.*.observation' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
