<?php

namespace App\Http\Requests\AcademicYear;

use App\Models\AcademicYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreAcademicYearRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', AcademicYear::class) ?? false;
    }

    public function rules(): array
    {
        return [
            // Only super admins choose the institution; admins/managers are bound to their own.
            'institution_id' => [$this->user()?->isSuperAdmin() ? 'required' : 'prohibited', 'integer', 'exists:institutions,id'],
            'name' => ['required', 'string', 'max:20'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after:start_date'],
            'activate' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [fn (Validator $v) => self::validateNameAndDates($v, $this->input('name'), $this->input('start_date'), $this->input('end_date'))];
    }

    public static function validateNameAndDates(Validator $v, ?string $name, ?string $start, ?string $end): void
    {
        if ($name === null) {
            return;
        }
        $parsed = AcademicYear::parseName($name);
        if (! $parsed) {
            $v->errors()->add('name', 'The name must look like 2026/2027 (two consecutive years).');

            return;
        }
        if ($start && substr($start, 0, 4) !== (string) $parsed[0]) {
            $v->errors()->add('start_date', "The start date must be in {$parsed[0]}.");
        }
        if ($end && substr($end, 0, 4) !== (string) $parsed[1]) {
            $v->errors()->add('end_date', "The end date must be in {$parsed[1]}.");
        }
    }
}
