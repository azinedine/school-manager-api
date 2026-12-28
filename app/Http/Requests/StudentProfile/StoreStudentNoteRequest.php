<?php

namespace App\Http\Requests\StudentProfile;

use App\Models\StudentNote;
use Illuminate\Foundation\Http\FormRequest;

class StoreStudentNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        $student = $this->route('gradeStudent');
        $user = $this->user();
        if (! $user) {
            return false;
        }

        // Administrative notes are restricted to institution staff.
        if ($this->input('category') === StudentNote::ADMINISTRATIVE) {
            return $user->can('manageAdministrativeNotes', $student);
        }

        return $user->can('manageRecords', $student);
    }

    public function rules(): array
    {
        return [
            'category' => ['required', 'in:'.implode(',', StudentNote::CATEGORIES)],
            'content' => ['required', 'string', 'max:2000'],
            'noted_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }
}
