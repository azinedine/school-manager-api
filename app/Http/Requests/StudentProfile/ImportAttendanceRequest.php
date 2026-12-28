<?php

namespace App\Http\Requests\StudentProfile;

use Illuminate\Foundation\Http\FormRequest;

class ImportAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manageRecords', $this->route('gradeStudent')) ?? false;
    }

    public function rules(): array
    {
        return [
            'records' => ['required', 'array', 'min:1', 'max:500'],
            'records.*.id' => ['required', 'uuid', 'distinct'],
            'records.*.term' => ['required', 'integer', 'in:1,2,3'],
            'records.*.date' => ['required', 'date_format:Y-m-d'],
            'records.*.time' => ['nullable', 'date_format:H:i'],
            'records.*.type' => ['required', 'in:absence,tardiness'],
        ];
    }
}
