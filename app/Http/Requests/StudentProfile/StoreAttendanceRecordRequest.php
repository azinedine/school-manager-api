<?php

namespace App\Http\Requests\StudentProfile;

use Illuminate\Foundation\Http\FormRequest;

class StoreAttendanceRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manageRecords', $this->route('gradeStudent')) ?? false;
    }

    public function rules(): array
    {
        return [
            'id' => ['nullable', 'uuid'],
            'term' => ['required', 'integer', 'in:1,2,3'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'time' => ['nullable', 'date_format:H:i'],
            'type' => ['required', 'in:absence,tardiness'],
            'justified' => ['sometimes', 'boolean'],
            'justification_reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
