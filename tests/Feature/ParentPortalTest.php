<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\Institution;
use App\Models\StudentAttendanceRecord;
use App\Models\StudentNote;
use App\Models\StudentReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ParentPortalTest extends TestCase
{
    use RefreshDatabase;

    private Institution $inst;

    private User $admin;

    private User $teacher;

    private User $parentA;

    private User $parentB;

    private GradeStudent $childA;

    private GradeStudent $childB;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('wilayas')->insert(['id' => 1, 'code' => '16', 'name' => 'Alger', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('municipalities')->insert(['id' => 1, 'wilaya_id' => 1, 'name' => 'Centre', 'created_at' => now(), 'updated_at' => now()]);

        $this->inst = Institution::factory()->create(['allow_parent_messaging' => true]);
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'institution_id' => $this->inst->id]);
        $this->teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->inst->id]);
        $this->parentA = User::factory()->create(['role' => 'parent', 'status' => 'active', 'institution_id' => $this->inst->id]);
        $this->parentB = User::factory()->create(['role' => 'parent', 'status' => 'active', 'institution_id' => $this->inst->id]);

        $year = AcademicYear::create([
            'institution_id' => $this->inst->id,
            'name' => '2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-07-31',
            'status' => 'active',
        ]);

        $class = GradeClass::create([
            'user_id' => $this->teacher->id,
            'name' => '2AM1',
            'subject' => 'Mathematics',
            'grade_level' => '2AM',
            'academic_year' => $year->name,
            'academic_year_id' => $year->id,
        ]);

        $this->childA = $class->students()->create(['first_name' => 'Yacine', 'last_name' => 'Amrani', 'sort_order' => 1]);
        $this->childB = $class->students()->create(['first_name' => 'Lina', 'last_name' => 'Brahimi', 'sort_order' => 2]);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/admin/parent-links', [
            'parent_id' => $this->parentA->id,
            'grade_student_id' => $this->childA->id,
            'relationship' => 'father',
        ])->assertCreated();

        $this->postJson('/api/v1/admin/parent-links', [
            'parent_id' => $this->parentB->id,
            'grade_student_id' => $this->childB->id,
            'relationship' => 'mother',
        ])->assertCreated();
    }

    public function test_parent_cannot_link_students_or_access_other_families_children(): void
    {
        Sanctum::actingAs($this->parentA);

        // Cannot self-link
        $this->postJson('/api/v1/admin/parent-links', [
            'parent_id' => $this->parentA->id,
            'grade_student_id' => $this->childB->id,
        ])->assertForbidden();

        // Can access own child
        $this->getJson('/api/v1/parent/children')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->childA->id);
        $this->getJson("/api/v1/parent/children/{$this->childA->id}/overview")->assertOk();

        // Cannot access another family's child on ANY endpoint
        foreach (['overview', 'academics', 'attendance', 'behavior', 'report'] as $ep) {
            $this->getJson("/api/v1/parent/children/{$this->childB->id}/{$ep}")->assertForbidden();
        }
    }

    public function test_sensitive_administrative_notes_and_draft_reports_are_protected(): void
    {
        StudentNote::create([
            'grade_student_id' => $this->childA->id,
            'author_id' => $this->teacher->id,
            'category' => StudentNote::POSITIVE,
            'content' => 'Great participation',
            'noted_on' => now()->toDateString(),
        ]);
        StudentNote::create([
            'grade_student_id' => $this->childA->id,
            'author_id' => $this->admin->id,
            'category' => StudentNote::ADMINISTRATIVE,
            'content' => 'INTERNAL_STAFF_SECRET',
            'noted_on' => now()->toDateString(),
        ]);

        StudentReport::create([
            'institution_id' => $this->inst->id,
            'teacher_id' => $this->teacher->id,
            'student_id' => $this->childA->id,
            'report_number' => 'R-DRAFT',
            'academic_year' => '2026-2027',
            'report_date' => now()->toDateString(),
            'incident_description' => 'Internal draft',
            'status' => 'draft',
        ]);
        StudentReport::create([
            'institution_id' => $this->inst->id,
            'teacher_id' => $this->teacher->id,
            'student_id' => $this->childA->id,
            'report_number' => 'R-FINAL',
            'academic_year' => '2026-2027',
            'report_date' => now()->toDateString(),
            'incident_description' => 'Official warning',
            'sanctions' => ['warning'],
            'status' => 'finalized',
        ]);

        Sanctum::actingAs($this->parentA);
        $behavior = $this->getJson("/api/v1/parent/children/{$this->childA->id}/behavior")->assertOk();

        $behavior->assertJsonCount(1, 'data.positive_notes')
            ->assertJsonCount(1, 'data.disciplinary_reports')
            ->assertJsonPath('data.disciplinary_reports.0.report_number', 'R-FINAL')
            ->assertDontSee('INTERNAL_STAFF_SECRET')
            ->assertDontSee('R-DRAFT');
    }

    public function test_academics_attendance_notifications_and_report_endpoints(): void
    {
        $this->childA->grades()->create(['term' => 1, 'behavior' => 5, 'applications' => 4, 'notebook' => 4, 'assignment' => 14, 'exam' => 15]);
        StudentAttendanceRecord::create([
            'id' => (string) Str::uuid(),
            'grade_student_id' => $this->childA->id,
            'term' => 1,
            'date' => now()->toDateString(),
            'type' => 'absence',
            'justified' => false,
        ]);

        Sanctum::actingAs($this->parentA);

        $this->getJson("/api/v1/parent/children/{$this->childA->id}/academics")
            ->assertOk()
            ->assertJsonPath('data.academics.enrollments.0.terms.0.has_results', true);

        $this->getJson("/api/v1/parent/children/{$this->childA->id}/attendance")
            ->assertOk()
            ->assertJsonPath('data.summary.unjustified_absences', 1)
            ->assertJsonPath('data.permissions.can_edit_attendance', false);

        $this->getJson('/api/v1/parent/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'UNJUSTIFIED_ABSENCES');

        $this->getJson("/api/v1/parent/children/{$this->childA->id}/report")
            ->assertOk()
            ->assertJsonPath('data.overview.student.first_name', 'Yacine');
    }

    public function test_announcements_and_messaging_respect_institution_policy(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/admin/announcements', [
            'title' => 'Parent Meeting',
            'body' => 'Saturday at 10:00',
            'audience' => 'parents',
        ])->assertCreated();

        Sanctum::actingAs($this->parentA);
        $this->getJson('/api/v1/parent/announcements')->assertOk()->assertJsonCount(1, 'data');

        // Messaging allowed when institution policy permits
        $this->postJson('/api/v1/parent/messages', [
            'subject' => 'Question',
            'body' => 'When are exams?',
            'grade_student_id' => $this->childA->id,
        ])->assertCreated();

        // Cannot send message referencing another family's child
        $this->postJson('/api/v1/parent/messages', [
            'subject' => 'Hack',
            'body' => 'Test',
            'grade_student_id' => $this->childB->id,
        ])->assertForbidden();

        // Disable messaging in institution policy -> 403
        $this->inst->update(['allow_parent_messaging' => false]);
        $this->postJson('/api/v1/parent/messages', [
            'subject' => 'Blocked',
            'body' => 'Should fail',
        ])->assertForbidden();
    }
}
