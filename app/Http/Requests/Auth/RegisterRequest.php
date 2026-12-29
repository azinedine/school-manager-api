<?php

namespace App\Http\Requests\Auth;

use App\Enums\EducationLevel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\Validator;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $phoneRegex = ['regex:/^(\+?\d{1,3}[- ]?)?\d{8,12}$/'];

        return [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // Never allow super_admin or manager via public registration
            'role' => ['required', 'string', 'in:admin,teacher,student,parent'],
            'education_level' => ['nullable', 'string', 'in:middle,secondary'],
            'wilaya' => ['required', 'string'],
            'municipality' => ['required', 'string'],
            'institution_id' => [
                'required',
                'integer',
                Rule::exists('institutions', 'id')
                    ->where('wilaya_id', (int) $this->input('wilaya'))
                    ->where('municipality_id', (int) $this->input('municipality'))
                    ->when(
                        $this->filled('education_level'),
                        fn ($rule) => $rule->where('type', $this->input('education_level'))
                    ),
            ],

            // Personal fields (required for teacher & student)
            'gender' => ['required_if:role,teacher,student', 'nullable', 'in:male,female'],
            'date_of_birth' => ['required_if:role,teacher,student', 'nullable', 'date', 'before:today'],

            // Teacher fields
            'phone' => ['required_if:role,teacher', 'nullable', 'string', 'max:20', ...$phoneRegex],
            'years_of_experience' => ['required_if:role,teacher', 'nullable', 'integer', 'min:0', 'max:60'],
            'subjects' => ['required_if:role,teacher', 'nullable', 'array', 'min:1', 'max:2'],
            'levels' => ['required_if:role,teacher', 'nullable', 'array', 'min:1'],

            // Student fields
            'class' => ['required_if:role,student', 'nullable', 'string', 'max:100'],

            // Parent fields
            'linked_student_id' => ['required_if:role,parent', 'nullable', 'string', 'max:100'],

            // Admin fields
            'department' => ['required_if:role,admin', 'nullable', 'string', 'max:255'],
            'position' => ['required_if:role,admin', 'nullable', 'string', 'max:255'],
            'date_of_hiring' => ['required_if:role,admin', 'nullable', 'date', 'before_or_equal:today'],
            'work_phone' => ['required_if:role,admin', 'nullable', 'string', 'max:20', ...$phoneRegex],
            'office_location' => ['required_if:role,admin', 'nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $levelValue = $this->input('education_level');
                if (! $levelValue) {
                    return;
                }

                $educationLevel = EducationLevel::tryFrom((string) $levelValue);
                if (! $educationLevel) {
                    return;
                }

                $role = $this->input('role');

                if ($role === 'student' && $this->filled('class')) {
                    if (! $educationLevel->isGradeAllowed((string) $this->input('class'))) {
                        $validator->errors()->add(
                            'class',
                            'The selected grade does not belong to the selected education level.'
                        );
                    }
                }

                if ($role === 'teacher' && is_array($this->input('levels'))) {
                    foreach ($this->input('levels') as $grade) {
                        if (! $educationLevel->isGradeAllowed((string) $grade)) {
                            $validator->errors()->add(
                                'levels',
                                'One or more selected grades do not belong to the selected education level.'
                            );
                            break;
                        }
                    }
                }
            },
        ];
    }
}
