<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\Institution;
use App\Models\ParentStudentLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    private Institution $inst;

    private User $admin;

    private User $teacher;

    private User $parent;

    private User $unrelatedParent;

    private GradeStudent $student;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('wilayas')->insert(['id' => 1, 'code' => '16', 'name' => 'Alger', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('municipalities')->insert(['id' => 1, 'wilaya_id' => 1, 'name' => 'Centre', 'created_at' => now(), 'updated_at' => now()]);

        $this->inst = Institution::factory()->create();
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'institution_id' => $this->inst->id]);
        $this->teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->inst->id]);
        $this->parent = User::factory()->create(['role' => 'parent', 'status' => 'active', 'institution_id' => $this->inst->id]);
        $this->unrelatedParent = User::factory()->create(['role' => 'parent', 'status' => 'active', 'institution_id' => $this->inst->id]);

        $year = AcademicYear::create([
            'institution_id' => $this->inst->id,
            'name' => '2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-07-31',
            'status' => 'active',
        ]);

        $class = GradeClass::create([
            'user_id' => $this->teacher->id,
            'name' => '4AM2',
            'academic_year' => $year->name,
            'academic_year_id' => $year->id,
        ]);

        $this->student = $class->students()->create([
            'first_name' => 'PrivateFirstName',
            'last_name' => 'PrivateLastName',
            'sort_order' => 1,
        ]);

        ParentStudentLink::create([
            'parent_id' => $this->parent->id,
            'grade_student_id' => $this->student->id,
            'relationship' => 'father',
        ]);
    }

    public function test_absence_notifies_only_linked_parent_without_pii(): void
    {
        Sanctum::actingAs($this->teacher);
        $this->postJson("/api/v1/grade-students/{$this->student->id}/attendance", [
            'term' => 1,
            'date' => now()->toDateString(),
            'type' => 'absence',
        ])->assertCreated();

        // Linked parent receives notification, with NO student PII
        Sanctum::actingAs($this->parent);
        $res = $this->getJson('/api/v1/notifications')->assertOk();
        $res->assertJsonPath('meta.unread_count', 1)
            ->assertJsonPath('data.0.data.category', 'attendance')
            ->assertDontSee('PrivateFirstName')
            ->assertDontSee('PrivateLastName');

        $notifId = $res->json('data.0.id');

        // Unrelated parent receives 0 notifications and cannot mark parent's notification as read
        Sanctum::actingAs($this->unrelatedParent);
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.unread_count', 0);
        $this->postJson("/api/v1/notifications/{$notifId}/read")->assertNotFound();

        // Linked parent marks as read
        Sanctum::actingAs($this->parent);
        $this->postJson("/api/v1/notifications/{$notifId}/read")->assertOk();
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.unread_count', 0);
    }

    public function test_user_preferences_disable_specific_categories_and_mark_all_read(): void
    {
        Sanctum::actingAs($this->parent);
        $this->putJson('/api/v1/notifications/preferences', [
            'attendance' => false,
            'academic' => true,
        ])->assertOk()->assertJsonPath('data.attendance', false);

        // Attendance notification suppressed by preference
        Sanctum::actingAs($this->teacher);
        $this->postJson("/api/v1/grade-students/{$this->student->id}/attendance", [
            'term' => 1,
            'date' => now()->toDateString(),
            'type' => 'absence',
        ])->assertCreated();

        // Grade notification still delivered (new_grades + academic_alert since average < 10)
        $this->putJson("/api/v1/grade-students/{$this->student->id}/grades", [
            'term' => 1,
            'behavior' => 3,
            'applications' => 3,
            'notebook' => 3,
            'assignment' => 6,
            'exam' => 7,
        ])->assertOk();

        Sanctum::actingAs($this->parent);
        $this->getJson('/api/v1/notifications?category=attendance')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/notifications?category=academic')->assertOk()->assertJsonCount(2, 'data');

        $this->postJson('/api/v1/notifications/read-all')->assertOk();
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.unread_count', 0);
    }
}
