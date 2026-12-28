<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\Municipality;
use App\Models\User;
use App\Models\Wilaya;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register()
    {
        $wilaya = Wilaya::create(['code' => '16', 'name' => 'Alger', 'name_ar' => 'الجزائر']);
        $municipality = Municipality::create(['wilaya_id' => $wilaya->id, 'name' => 'Alger Centre']);
        $institution = Institution::create([
            'name' => 'Test School',
            'wilaya_id' => $wilaya->id,
            'municipality_id' => $municipality->id,
            'type' => 'primary',
            'is_active' => true,
        ]);

        $response = $this->postJson('/api/register', [
            'name' => 'تلميذ تجريبي',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => 'student',
            'gender' => 'male',
            'date_of_birth' => '2012-05-10',
            'class' => '5A',
            'wilaya' => (string) $wilaya->id,
            'municipality' => (string) $municipality->id,
            'institution_id' => $institution->id,
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'access_token',
                'token_type',
                'user' => ['id', 'name', 'email'],
            ])
            ->assertJsonPath('user.name', 'تلميذ تجريبي')
            ->assertJsonPath('user.name_ar', 'تلميذ تجريبي');

        $this->assertDatabaseHas('users', [
            'email' => 'test@example.com',
            'name' => 'تلميذ تجريبي',
            'gender' => 'male',
            'date_of_birth' => '2012-05-10',
        ]);
    }

    public function test_user_can_login()
    {
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => 'password', // Factory hashes this
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'test@example.com',
            'password' => 'password',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'access_token',
                'token_type',
                'user',
            ]);
    }

    public function test_login_fails_with_invalid_credentials()
    {
        $user = User::factory()->create([
            'email' => 'test@example.com',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'test@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_user_can_logout()
    {
        $user = User::factory()->create();

        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/logout');

        $response->assertStatus(200)
            ->assertJson(['message' => 'Logged out successfully']);

        $this->assertEquals(0, $user->tokens()->count());
    }

    public function test_user_can_get_profile()
    {
        $user = User::factory()->create();
        $token = $user->createToken('auth_token')->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson('/api/user');

        $response->assertStatus(200)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email', $user->email);
    }

    public function test_teacher_and_admin_can_register_and_location_mismatch_is_rejected(): void
    {
        $wilaya = Wilaya::create(['code' => '16', 'name' => 'Alger', 'name_ar' => 'الجزائر']);
        $m1 = Municipality::create(['wilaya_id' => $wilaya->id, 'name' => 'Centre']);
        $m2 = Municipality::create(['wilaya_id' => $wilaya->id, 'name' => 'Hydra']);
        $inst1 = Institution::create([
            'name' => 'School 1', 'wilaya_id' => $wilaya->id, 'municipality_id' => $m1->id, 'type' => 'middle', 'is_active' => true,
        ]);

        // Location mismatch: inst1 is in m1, submitted with m2 -> 422
        $this->postJson('/api/register', [
            'name' => 'Teacher One',
            'email' => 't1@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'teacher',
            'wilaya' => (string) $wilaya->id,
            'municipality' => (string) $m2->id,
            'institution_id' => $inst1->id,
            'gender' => 'male',
            'date_of_birth' => '1990-01-01',
            'phone' => '0550123456',
            'years_of_experience' => 5,
            'subjects' => ['arabic'],
            'levels' => ['1AM'],
        ])->assertStatus(422)->assertJsonValidationErrors('institution_id');

        // Valid Teacher
        $this->postJson('/api/register', [
            'name' => 'Teacher One',
            'email' => 't1@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'teacher',
            'wilaya' => (string) $wilaya->id,
            'municipality' => (string) $m1->id,
            'institution_id' => $inst1->id,
            'gender' => 'male',
            'date_of_birth' => '1990-01-01',
            'phone' => '0550123456',
            'years_of_experience' => 5,
            'subjects' => ['arabic'],
            'levels' => ['1AM'],
        ])->assertCreated()
            ->assertJsonPath('user.role', 'teacher')
            ->assertJsonPath('user.name', 'Teacher One')
            ->assertJsonPath('user.name_ar', 'Teacher One');

        // Valid Administrator
        $this->postJson('/api/register', [
            'name' => 'Admin One',
            'email' => 'a1@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'admin',
            'wilaya' => (string) $wilaya->id,
            'municipality' => (string) $m1->id,
            'institution_id' => $inst1->id,
            'department' => 'Academic Affairs',
            'position' => 'Principal',
            'date_of_hiring' => '2020-09-01',
            'work_phone' => '021000111',
            'office_location' => 'Building A',
            'notes' => 'Main administrator',
        ])->assertCreated()->assertJsonPath('user.role', 'admin');
    }
}
