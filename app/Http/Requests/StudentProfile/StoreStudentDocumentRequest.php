<?php

namespace App\Http\Requests\StudentProfile;

use App\Models\StudentDocument;
use Illuminate\Foundation\Http\FormRequest;

class StoreStudentDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manageRecords', $this->route('gradeStudent')) ?? false;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'in:'.implode(',', StudentDocument::TYPES)],
            'title' => ['required', 'string', 'max:150'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ];
    }
}
