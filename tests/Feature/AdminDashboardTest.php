<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\Institution;
use App\Models\StudentAttendanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Institution $inst;

    private Institution $other;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('wilayas')->insert(['id' => 1, 'code' => '16', 'name' => 'Alger', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('municipalities')->insert(['id' => 1, 'wilaya_id' => 1, 'name' => 'Centre', 'created_at' => now(), 'updated_at' => now()]);

        $this->inst = Institution::factory()->create();
        $this->other = Institution::factory()->create();
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'institution_id' => $this->inst->id]);
    }

    public function test_non_admin_cannot_access_admin_dashboard(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->inst->id]);
        Sanctum::actingAs($teacher);

        $this->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    public function test_admin_dashboard_aggregates_real_institution_data_and_isolates_tenants(): void
    {
        $year = AcademicYear::create([
            'institution_id' => $this->inst->id,
            'name' => '2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-07-31',
            'status' => 'active',
        ]);

        $teacher = User::factory()->create([
            'role' => 'teacher',
            'status' => 'active',
            'institution_id' => $this->inst->id,
            'subjects' => ['Mathematics'],
        ]);

        $class = GradeClass::create([
            'user_id' => $teacher->id,
            'name' => '4AM1',
            'subject' => 'Mathematics',
            'grade_level' => '4AM',
            'academic_year' => $year->name,
            'academic_year_id' => $year->id,
        ]);

        $s1 = $class->students()->create(['first_name' => 'Ali', 'last_name' => 'Ben', 'sort_order' => 1]);
        $s1->grades()->create(['term' => 1, 'behavior' => 5, 'applications' => 4, 'notebook' => 4, 'assignment' => 5, 'exam' => 5]);

        StudentAttendanceRecord::create([
            'id' => (string) Str::uuid(),
            'grade_student_id' => $s1->id,
            'term' => 1,
            'date' => now()->toDateString(),
            'type' => 'absence',
            'justified' => false,
        ]);

        // Foreign institution data that must NOT leak into this dashboard
        $foreignYear = AcademicYear::create([
            'institution_id' => $this->other->id,
            'name' => '2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-07-31',
            'status' => 'active',
        ]);
        $foreignTeacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->other->id]);
        $foreignClass = GradeClass::create([
            'user_id' => $foreignTeacher->id,
            'name' => 'FOREIGN',
            'academic_year' => $foreignYear->name,
            'academic_year_id' => $foreignYear->id,
        ]);
        $foreignClass->students()->create(['first_name' => 'Other', 'last_name' => 'Student', 'sort_order' => 1]);

        Sanctum::actingAs($this->admin);
        $res = $this->getJson('/api/v1/admin/dashboard')->assertOk();

        $res->assertJsonPath('data.general.total_students', 1)
            ->assertJsonPath('data.general.total_teachers', 1)
            ->assertJsonPath('data.general.total_classes', 1)
            ->assertJsonPath('data.general.active_academic_year.name', '2026/2027')
            ->assertJsonPath('data.attendance_monitoring.today_absences', 1)
            ->assertJsonCount(1, 'data.academic_analytics.by_class')
            ->assertJsonCount(1, 'data.academic_analytics.students_requiring_support')
            ->assertJsonCount(1, 'data.administrative_overview.teacher_assignments');
    }
}
