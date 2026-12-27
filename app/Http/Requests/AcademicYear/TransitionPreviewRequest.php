<?php

namespace App\Http\Requests\AcademicYear;

use Illuminate\Foundation\Http\FormRequest;

class TransitionPreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('transition', $this->route('academicYear')) ?? false;
    }

    public function rules(): array
    {
        return [
            'to_year_id' => ['required', 'integer', 'exists:academic_years,id'],
        ];
    }
}
