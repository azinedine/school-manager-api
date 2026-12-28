<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\Institution;
use App\Models\StudentReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentProfileTest extends TestCase
{
    use RefreshDatabase;

    private Institution $inst;

    private Institution $other;

    private User $teacher;

    private AcademicYear $year;

    private GradeClass $class;

    private GradeStudent $student;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('wilayas')->insert(['id' => 1, 'code' => '16', 'name' => 'Alger', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('municipalities')->insert(['id' => 1, 'wilaya_id' => 1, 'name' => 'Centre', 'created_at' => now(), 'updated_at' => now()]);
        $this->inst = Institution::factory()->create();
        $this->other = Institution::factory()->create();
        $this->teacher = $this->user('teacher');
        $this->year = AcademicYear::create([
            'institution_id' => $this->inst->id, 'name' => '2026/2027',
            'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active',
        ]);
        $this->class = $this->makeClass($this->teacher, $this->year, '4AP1');
        $this->student = $this->class->students()->create(['student_number' => 'S1', 'last_name' => 'Doe', 'first_name' => 'Amel', 'sort_order' => 1, 'date_of_birth' => '2015-03-02']);
    }

    private function user(string $role, ?Institution $inst = null): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active', 'institution_id' => ($inst ?? $this->inst)->id]);
    }

    private function makeClass(User $t, AcademicYear $y, string $name): GradeClass
    {
        return GradeClass::create([
            'user_id' => $t->id, 'name' => $name, 'subject' => 'Math', 'grade_level' => '4AP',
            'academic_year' => $y->name, 'academic_year_id' => $y->id,
        ]);
    }

    private function url(string $suffix = '', ?GradeStudent $s = null): string
    {
        return '/api/v1/grade-students/'.($s ?? $this->student)->id.'/profile'.$suffix;
    }

    // ------------------------------------------------------------ access

    public function test_access_rules(): void
    {
        // owner
        Sanctum::actingAs($this->teacher);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.student.last_name', 'Doe');

        // another teacher (same institution) is refused
        Sanctum::actingAs($this->user('teacher'));
        foreach (['', '/academics', '/attendance', '/behavior', '/documents', '/timeline'] as $s) {
            $this->getJson($this->url($s))->assertForbidden();
        }

        // admin of the same institution allowed, admin of another institution refused
        Sanctum::actingAs($this->user('admin'));
        $this->getJson($this->url())->assertOk();
        Sanctum::actingAs($this->user('admin', $this->other));
        $this->getJson($this->url())->assertForbidden();

        // student / parent accounts have no access and no directory
        foreach (['student', 'parent'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson($this->url())->assertForbidden();
            $this->getJson('/api/v1/student-profiles')->assertForbidden();
        }

        // super admin
        Sanctum::actingAs(User::factory()->create(['role' => 'super_admin', 'status' => 'active']));
        $this->getJson($this->url())->assertOk();
    }

    public function test_directory_is_scoped_by_role_and_searchable(): void
    {
        $t2 = $this->user('teacher');
        $c2 = $this->makeClass($t2, $this->year, 'B');
        $c2->students()->create(['last_name' => 'Zed', 'first_name' => 'Bob', 'sort_order' => 1]);
        $foreignYear = AcademicYear::create(['institution_id' => $this->other->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'active']);
        $this->makeClass($this->user('teacher', $this->other), $foreignYear, 'F')->students()->create(['last_name' => 'Far', 'first_name' => 'Away', 'sort_order' => 1]);

        Sanctum::actingAs($this->teacher);
        $this->getJson('/api/v1/student-profiles')->assertOk()->assertJsonCount(1, 'data');

        Sanctum::actingAs($this->user('admin'));
        $this->getJson('/api/v1/student-profiles')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/student-profiles?search=Zed')->assertJsonCount(1, 'data')->assertJsonPath('data.0.last_name', 'Zed');
    }

    // ------------------------------------------------------------ academics

    public function test_academics_computes_only_real_results_and_spans_years(): void
    {
        // Year 1 (closed) enrollment with graded term 1, then carried over to current year
        $old = AcademicYear::create(['institution_id' => $this->inst->id, 'name' => '2025/2026', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'status' => 'closed']);
        $oldClass = $this->makeClass($this->teacher, $old, '3AP1');
        $oldStudent = $oldClass->students()->create(['last_name' => 'Doe', 'first_name' => 'Amel', 'sort_order' => 1]);
        $this->student->update(['previous_grade_student_id' => $oldStudent->id]);

        $oldStudent->grades()->create(['term' => 1, 'behavior' => 5, 'applications' => 4, 'notebook' => 3, 'assignment' => 14, 'exam' => 16]);
        $oldStudent->grades()->create(['term' => 2, 'behavior' => 5, 'applications' => 5, 'notebook' => 5, 'assignment' => 0, 'exam' => 0]); // default row, no results
        // 1 absence + 2 tardiness in term 1
        foreach ([['absence', '2025-10-01'], ['tardiness', '2025-10-02'], ['tardiness', '2025-10-03']] as [$type, $date]) {
            DB::table('student_attendance_records')->insert([
                'id' => (string) Str::uuid(), 'grade_student_id' => $oldStudent->id, 'term' => 1, 'date' => $date, 'type' => $type,
                'justified' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Sanctum::actingAs($this->teacher);
        $res = $this->getJson($this->url('/academics'))->assertOk();
        $enr = $res->json('data.enrollments');

        $this->assertCount(2, $enr);
        $this->assertSame('2025/2026', $enr[0]['academic_year']['name']);
        $this->assertTrue($enr[1]['is_current']);

        $t1 = $enr[0]['terms'][0];
        // CA = (5+4+3 + (5-2) + (5-1)) * 20/25 = 19*0.8 = 15.2 ; avg = (15.2+14+16)/3 = 15.07
        $this->assertSame(15.2, $t1['continuous_assessment']);
        $this->assertSame(15.07, $t1['average']);
        $this->assertSame('veryGood', $t1['remark']);

        $t2 = $enr[0]['terms'][1];
        $this->assertFalse($t2['has_results']);
        $this->assertNull($t2['average']);
        $this->assertSame(15.07, $enr[0]['year_average'], 'ungraded terms are excluded from yearly average');
        $this->assertNull($enr[1]['year_average']);
        $this->assertSame(1, $enr[0]['terms_with_results']);
    }

    // ------------------------------------------------------------ attendance

    public function test_attendance_write_through_is_idempotent_and_justifiable(): void
    {
        Sanctum::actingAs($this->teacher);
        $id = (string) Str::uuid();
        $payload = ['id' => $id, 'term' => 1, 'date' => '2026-10-05', 'time' => '08:30', 'type' => 'absence'];

        $this->postJson("/api/v1/grade-students/{$this->student->id}/attendance", $payload)->assertCreated();
        $this->postJson("/api/v1/grade-students/{$this->student->id}/attendance", $payload)->assertOk(); // replay
        $this->assertDatabaseCount('student_attendance_records', 1);

        $this->patchJson("/api/v1/attendance-records/{$id}", ['justified' => true, 'justification_reason' => 'Medical'])
            ->assertOk()->assertJsonPath('data.justified', true);

        $att = $this->getJson($this->url('/attendance'))->assertOk();
        $att->assertJsonPath('data.summary.absences', 1)
            ->assertJsonPath('data.summary.justified_absences', 1)
            ->assertJsonPath('data.summary.unjustified_absences', 0);

        // import skips known ids and adds new ones
        $res = $this->postJson("/api/v1/grade-students/{$this->student->id}/attendance/import", ['records' => [
            ['id' => $id, 'term' => 1, 'date' => '2026-10-05', 'type' => 'absence'],
            ['id' => (string) Str::uuid(), 'term' => 1, 'date' => '2026-10-06', 'type' => 'tardiness'],
        ]])->assertOk();
        $res->assertJsonPath('data.created', 1)->assertJsonPath('data.skipped', 1);

        // future dates rejected
        $this->postJson("/api/v1/grade-students/{$this->student->id}/attendance", ['term' => 1, 'date' => now()->addDays(3)->toDateString(), 'type' => 'absence'])->assertStatus(422);

        $this->deleteJson("/api/v1/attendance-records/{$id}")->assertOk();
        $this->assertDatabaseCount('student_attendance_records', 1);
    }

    public function test_attendance_cannot_be_written_by_others_or_in_locked_year(): void
    {
        $payload = ['term' => 1, 'date' => '2026-10-05', 'type' => 'absence'];
        Sanctum::actingAs($this->user('teacher'));
        $this->postJson("/api/v1/grade-students/{$this->student->id}/attendance", $payload)->assertForbidden();

        $this->year->update(['status' => 'closed']);
        Sanctum::actingAs($this->teacher);
        $this->postJson("/api/v1/grade-students/{$this->student->id}/attendance", $payload)->assertStatus(423);
        $this->getJson($this->url('/attendance'))->assertOk()->assertJsonPath('data.permissions.can_edit_attendance', false);
    }

    // ------------------------------------------------------------ behaviour & restricted notes

    public function test_administrative_notes_are_restricted_to_staff(): void
    {
        $base = "/api/v1/grade-students/{$this->student->id}/notes";
        $today = now()->toDateString();

        Sanctum::actingAs($this->teacher);
        $this->postJson($base, ['category' => 'positive', 'content' => 'Helps classmates', 'noted_on' => $today])->assertCreated();
        $this->postJson($base, ['category' => 'negative', 'content' => 'Talks in class', 'noted_on' => $today])->assertCreated();
        $this->postJson($base, ['category' => 'administrative', 'content' => 'secret', 'noted_on' => $today])->assertForbidden();

        Sanctum::actingAs($this->user('admin'));
        $this->postJson($base, ['category' => 'administrative', 'content' => 'Family situation', 'noted_on' => $today])->assertCreated();
        $adminView = $this->getJson($this->url('/behavior'))->assertOk();
        $adminView->assertJsonCount(1, 'data.administrative_notes')->assertJsonPath('data.permissions.can_view_administrative_notes', true);
        $noteId = $adminView->json('data.administrative_notes.0.id');

        // teacher never sees them: not in behaviour, not in timeline, cannot delete
        Sanctum::actingAs($this->teacher);
        $teacherView = $this->getJson($this->url('/behavior'))->assertOk();
        $teacherView->assertJsonPath('data.administrative_notes', null)->assertJsonCount(1, 'data.positive_notes');
        $types = collect($this->getJson($this->url('/timeline'))->json('data.events'))->pluck('type');
        $this->assertContains('note_positive', $types);
        $this->assertNotContains('note_administrative', $types);
        $this->deleteJson("/api/v1/student-notes/{$noteId}")->assertForbidden();
    }

    public function test_behavior_includes_disciplinary_reports_and_review_follow_up(): void
    {
        StudentReport::create([
            'institution_id' => $this->inst->id, 'teacher_id' => $this->teacher->id, 'student_id' => $this->student->id,
            'report_number' => 'R-0001', 'academic_year' => '2026-2027', 'report_date' => '2026-10-10',
            'incident_description' => 'Fight', 'sanctions' => ['warning'], 'status' => 'finalized',
        ]);
        DB::table('student_weekly_reviews')->insert([
            'grade_student_id' => $this->student->id, 'grade_class_id' => $this->class->id, 'teacher_id' => $this->teacher->id,
            'year' => 2026, 'week_number' => 41, 'week_start_date' => '2026-10-05', 'observation_type' => 'NO_NOTEBOOK',
            'alert_resolved' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->teacher);
        $res = $this->getJson($this->url('/behavior'))->assertOk();
        $res->assertJsonCount(1, 'data.disciplinary_reports')
            ->assertJsonPath('data.disciplinary_reports.0.sanctions.0', 'warning')
            ->assertJsonPath('data.follow_up.open_alerts', 1);

        $overview = $this->getJson($this->url())->assertOk();
        $overview->assertJsonPath('data.behavior.reports', 1)->assertJsonPath('data.behavior.open_alerts', 1)
            ->assertJsonPath('data.performance', null); // no invented analytics when nothing is graded
    }

    // ------------------------------------------------------------ documents, transfers, timeline

    public function test_documents_upload_download_and_authorization(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->teacher);

        $this->postJson("/api/v1/grade-students/{$this->student->id}/documents", [
            'type' => 'medical', 'title' => 'Certificate', 'file' => UploadedFile::fake()->create('x.exe', 10),
        ])->assertStatus(422);

        $res = $this->postJson("/api/v1/grade-students/{$this->student->id}/documents", [
            'type' => 'medical', 'title' => 'Certificate', 'file' => UploadedFile::fake()->create('cert.pdf', 50, 'application/pdf'),
        ])->assertCreated();
        $id = $res->json('data.id');
        $this->assertArrayNotHasKey('path', $res->json('data'), 'storage path never leaks');

        $this->get("/api/v1/student-documents/{$id}/download")->assertOk();
        $this->getJson($this->url('/documents'))->assertJsonCount(1, 'data.documents');

        Sanctum::actingAs($this->user('teacher'));
        $this->get("/api/v1/student-documents/{$id}/download")->assertForbidden();
        $this->deleteJson("/api/v1/student-documents/{$id}")->assertForbidden();

        Sanctum::actingAs($this->teacher);
        $this->deleteJson("/api/v1/student-documents/{$id}")->assertOk();
        $this->assertDatabaseCount('student_documents', 0);
    }

    public function test_class_transfer_is_logged_and_shown_in_history_and_timeline(): void
    {
        $target = $this->makeClass($this->teacher, $this->year, '4AP2');
        Sanctum::actingAs($this->teacher);
        $this->postJson("/api/v1/grade-students/{$this->student->id}/move", ['grade_class_id' => $target->id])->assertOk();

        $docs = $this->getJson($this->url('/documents'))->assertOk();
        $docs->assertJsonCount(1, 'data.transfers')
            ->assertJsonPath('data.transfers.0.from_class', '4AP1')
            ->assertJsonPath('data.transfers.0.to_class', '4AP2')
            ->assertJsonCount(1, 'data.enrollment_history');

        $events = collect($this->getJson($this->url('/timeline'))->json('data.events'));
        $this->assertTrue($events->pluck('type')->contains('transferred'));
        $this->assertTrue($events->pluck('type')->contains('enrolled'));
        // newest first
        $dates = $events->pluck('date')->all();
        $sorted = $dates;
        rsort($sorted);
        $this->assertSame($sorted, $dates);
    }
}
