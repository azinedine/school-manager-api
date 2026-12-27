<?php

namespace App\Http\Requests\AcademicYear;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateAcademicYearRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('academicYear')) ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:20'],
            'start_date' => ['sometimes', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'date_format:Y-m-d', 'after:start_date'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $year = $this->route('academicYear');
            StoreAcademicYearRequest::validateNameAndDates(
                $v,
                $this->input('name', $year->name),
                $this->input('start_date', $year->start_date->toDateString()),
                $this->input('end_date', $year->end_date->toDateString()),
            );
            if (! $this->has('end_date') && $this->has('start_date') && $this->input('start_date') >= $year->end_date->toDateString()) {
                $v->errors()->add('start_date', 'The start date must be before the end date.');
            }
        }];
    }
}
