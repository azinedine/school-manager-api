<?php

namespace App\Http\Requests\StudentProfile;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAttendanceRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        $record = $this->route('attendanceRecord');

        return $this->user()?->can('manageRecords', $record->student) ?? false;
    }

    public function rules(): array
    {
        return [
            'term' => ['sometimes', 'integer', 'in:1,2,3'],
            'date' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:today'],
            'time' => ['nullable', 'date_format:H:i'],
            'type' => ['sometimes', 'in:absence,tardiness'],
            'justified' => ['sometimes', 'boolean'],
            'justification_reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
