<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Validation\ValidationException;

class AuthService
{
    /**
     * Register a new user.
     */
    public function register(array $data): array
    {
        // Defense-in-depth: never allow super_admin or manager via public registration
        $allowedPublicRoles = [User::ROLE_ADMIN, User::ROLE_TEACHER, User::ROLE_STUDENT, User::ROLE_PARENT];
        $role = in_array($data['role'] ?? User::ROLE_STUDENT, $allowedPublicRoles, true)
            ? ($data['role'] ?? User::ROLE_STUDENT)
            : User::ROLE_STUDENT;

        $attributes = [
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $role,
            'wilaya' => $data['wilaya'] ?? null,
            'municipality' => $data['municipality'] ?? null,
            'institution_id' => $data['institution_id'] ?? null,
            'status' => 'active',
        ];

        // Strict role-specific field whitelisting
        if ($role === User::ROLE_TEACHER) {
            $attributes += [
                'name_ar' => $data['name_ar'] ?? null,
                'gender' => $data['gender'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'phone' => $data['phone'] ?? null,
                'years_of_experience' => $data['years_of_experience'] ?? null,
                'employment_status' => 'active',
                'subjects' => $data['subjects'] ?? null,
                'levels' => $data['levels'] ?? null,
            ];
        } elseif ($role === User::ROLE_STUDENT) {
            $attributes += [
                'name_ar' => $data['name_ar'] ?? null,
                'gender' => $data['gender'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'class' => $data['class'] ?? null,
            ];
        } elseif ($role === User::ROLE_PARENT) {
            $attributes['linked_student_id'] = $data['linked_student_id'] ?? null;
        } elseif ($role === User::ROLE_ADMIN) {
            $attributes += [
                'department' => $data['department'] ?? null,
                'position' => $data['position'] ?? null,
                'date_of_hiring' => $data['date_of_hiring'] ?? null,
                'work_phone' => $data['work_phone'] ?? null,
                'office_location' => $data['office_location'] ?? null,
                'notes' => $data['notes'] ?? null,
            ];
        }

        $user = User::create($attributes);

        $token = $user->createToken('auth_token')->plainTextToken;

        return [
            'user' => new \App\Http\Resources\UserResource($user->load(['institution', 'wilaya', 'municipality'])),
            'access_token' => $token,
            'token_type' => 'Bearer',
        ];
    }

    /**
     * Login a user.
     *
     * @throws ValidationException
     */
    public function login(array $credentials): array
    {
        if (! auth()->attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['Invalid credentials.'],
            ]);
        }

        $user = User::where('email', $credentials['email'])->firstOrFail();

        // Update last login timestamp
        $user->update(['last_login_at' => now()]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return [
            'user' => new \App\Http\Resources\UserResource($user->load(['institution', 'wilaya', 'municipality'])),
            'access_token' => $token,
            'token_type' => 'Bearer',
        ];
    }

    /**
     * Logout the user.
     */
    public function logout(User $user): void
    {
        $user->currentAccessToken()->delete();
    }

    /**
     * Delete the user account.
     */
    public function deleteAccount(User $user): void
    {
        $user->tokens()->delete();
        $user->delete();
    }
}
