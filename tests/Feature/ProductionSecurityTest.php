<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\GradeClass;
use App\Models\Institution;
use App\Models\Role;
use App\Models\StudentReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Institution $instA;

    private Institution $instB;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('wilayas')->insert(['id' => 1, 'code' => '16', 'name' => 'Alger', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('municipalities')->insert(['id' => 1, 'wilaya_id' => 1, 'name' => 'Centre', 'created_at' => now(), 'updated_at' => now()]);

        $this->instA = Institution::factory()->create(['is_active' => true]);
        $this->instB = Institution::factory()->create(['is_active' => true]);
    }

    public function test_public_registration_blocks_privileged_roles(): void
    {
        foreach (['super_admin', 'manager'] as $role) {
            $this->postJson('/api/register', [
                'name' => 'Attacker',
                'email' => "attacker_{$role}@example.com",
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => $role,
                'wilaya' => '1',
                'municipality' => '1',
                'institution_id' => $this->instA->id,
            ])->assertStatus(422)->assertJsonValidationErrors('role');
        }
    }

    public function test_teacher_controller_requires_authorization_and_institution_scope(): void
    {
        $tA = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->instA->id]);
        $tB = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->instB->id]);
        $student = User::factory()->create(['role' => 'student', 'status' => 'active', 'institution_id' => $this->instA->id]);
        $adminA = User::factory()->create(['role' => 'admin', 'status' => 'active', 'institution_id' => $this->instA->id]);

        // Student cannot list or delete teachers
        Sanctum::actingAs($student);
        $this->getJson('/api/v1/teachers')->assertForbidden();
        $this->deleteJson("/api/v1/teachers/{$tA->id}")->assertForbidden();

        // Admin A only sees instA teachers and cannot delete instB teachers
        Sanctum::actingAs($adminA);
        $this->getJson('/api/v1/teachers')->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson("/api/v1/teachers/{$tB->id}")->assertForbidden();
    }

    public function test_role_controller_is_protected(): void
    {
        $role = Role::create(['name' => 'custom_role', 'display_name' => 'Custom', 'is_system' => false]);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->instA->id]);

        Sanctum::actingAs($teacher);
        $this->getJson('/api/v1/roles')->assertForbidden();
        $this->deleteJson("/api/v1/roles/{$role->id}")->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'institution_id' => $this->instA->id]);
        Sanctum::actingAs($admin);
        $this->deleteJson("/api/v1/roles/{$role->id}")->assertForbidden();
    }

    public function test_student_reports_enforce_ownership_institution_and_correct_metadata(): void
    {
        $year = AcademicYear::create([
            'institution_id' => $this->instA->id, 'name' => '2026/2027',
            'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active',
        ]);
        $teacherA = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->instA->id]);
        $teacherB = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->instB->id]);
        $classA = GradeClass::create(['user_id' => $teacherA->id, 'name' => '4AM1', 'academic_year' => $year->name, 'academic_year_id' => $year->id]);
        $studentA = $classA->students()->create(['first_name' => 'Ali', 'last_name' => 'Ben', 'sort_order' => 1]);

        // Teacher B cannot file a report against Teacher A's student
        Sanctum::actingAs($teacherB);
        $this->postJson('/api/v1/student-reports', [
            'student_id' => $studentA->id,
            'incident_description' => 'Fake',
            'report_date' => now()->toDateString(),
        ])->assertForbidden();

        // Teacher A files report -> institution_id, class_name, academic_year are resolved accurately
        Sanctum::actingAs($teacherA);
        $res = $this->postJson('/api/v1/student-reports', [
            'student_id' => $studentA->id,
            'incident_description' => 'Disruption',
            'report_date' => now()->toDateString(),
        ])->assertCreated();

        $res->assertJsonPath('data.academic_year', '2026/2027')
            ->assertJsonPath('data.student.class', '4AM1');

        $report = StudentReport::first();
        $this->assertSame($this->instA->id, $report->institution_id);

        // Teacher B cannot view, edit, or delete Teacher A's report
        Sanctum::actingAs($teacherB);
        $this->getJson("/api/v1/student-reports/{$report->id}")->assertForbidden();
        $this->putJson("/api/v1/student-reports/{$report->id}", ['incident_description' => 'Hack'])->assertForbidden();
        $this->deleteJson("/api/v1/student-reports/{$report->id}")->assertForbidden();
    }

    public function test_user_management_enforces_institution_isolation_and_blocks_role_escalation(): void
    {
        $adminA = User::factory()->create(['role' => 'admin', 'status' => 'active', 'institution_id' => $this->instA->id]);
        $teacherA = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->instA->id]);
        $teacherB = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->instB->id]);

        Sanctum::actingAs($adminA);

        // Cannot view, update, or delete users from another institution
        $this->getJson("/api/v1/users/{$teacherB->id}")->assertForbidden();
        $this->putJson("/api/v1/users/{$teacherB->id}", ['name' => 'Hacked'])->assertForbidden();
        $this->deleteJson("/api/v1/users/{$teacherB->id}")->assertForbidden();

        // Cannot escalate teacherA to admin
        $this->putJson("/api/v1/users/{$teacherA->id}", ['role' => 'admin'])->assertStatus(422)->assertJsonValidationErrors('role');
    }

    public function test_grade_student_reorder_cannot_modify_other_classes(): void
    {
        $tA = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->instA->id]);
        $tB = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->instA->id]);
        $cA = GradeClass::create(['user_id' => $tA->id, 'name' => 'A', 'academic_year' => '2026/2027']);
        $cB = GradeClass::create(['user_id' => $tB->id, 'name' => 'B', 'academic_year' => '2026/2027']);
        $sB = $cB->students()->create(['first_name' => 'B', 'last_name' => 'B', 'sort_order' => 1]);

        Sanctum::actingAs($tA);
        $this->postJson("/api/v1/grade-classes/{$cA->id}/students/reorder", [
            'order' => [$sB->id],
        ])->assertStatus(422);
    }

    public function test_anonymous_users_cannot_access_protected_endpoints(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
        $this->getJson('/api/v1/teachers')->assertUnauthorized();
        $this->getJson('/api/v1/roles')->assertUnauthorized();
        $this->getJson('/api/v1/student-reports')->assertUnauthorized();
        $this->getJson('/api/v1/users')->assertUnauthorized();
    }

    public function test_login_and_registration_rate_limits_return_429(): void
    {
        Cache::flush();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/login', ['email' => 'none@example.com', 'password' => 'wrong'])->assertStatus(422);
        }
        $this->postJson('/api/login', ['email' => 'none@example.com', 'password' => 'wrong'])->assertStatus(429);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/register', ['email' => 'bad'])->assertStatus(422);
        }
        $this->postJson('/api/register', ['email' => 'bad'])->assertStatus(429);
    }
}
