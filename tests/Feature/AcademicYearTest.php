<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AcademicYearTest extends TestCase
{
    use RefreshDatabase;

    private Institution $inst;

    private Institution $other;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('wilayas')->insert(['id' => 1, 'code' => '16', 'name' => 'Alger', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('municipalities')->insert(['id' => 1, 'wilaya_id' => 1, 'name' => 'Centre', 'created_at' => now(), 'updated_at' => now()]);
        $this->inst = Institution::factory()->create();
        $this->other = Institution::factory()->create();
    }

    private function user(string $role, ?Institution $inst = null): User
    {
        $u = User::factory()->create(['role' => $role, 'status' => 'active', 'institution_id' => ($inst ?? $this->inst)->id]);

        return $u;
    }

    private function year(Institution $inst, string $name, string $status = 'draft'): AcademicYear
    {
        [$s, $e] = AcademicYear::parseName($name);

        return AcademicYear::create([
            'institution_id' => $inst->id, 'name' => $name,
            'start_date' => "$s-09-01", 'end_date' => "$e-07-31", 'status' => $status,
        ]);
    }

    private function classWithStudents(User $teacher, AcademicYear $year, string $name, string $level, int $n = 3): GradeClass
    {
        $c = GradeClass::create([
            'user_id' => $teacher->id, 'name' => $name, 'grade_level' => $level, 'subject' => 'Math',
            'academic_year' => $year->name, 'academic_year_id' => $year->id,
        ]);
        for ($i = 1; $i <= $n; $i++) {
            $c->students()->create([
                'student_number' => "S$i", 'last_name' => "L$i", 'first_name' => "F$i", 'sort_order' => $i,
            ]);
        }

        return $c;
    }

    // ---------------------------------------------------------------- CRUD & rules

    public function test_admin_creates_year_for_own_institution_only(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $res = $this->postJson('/api/v1/academic-years', [
            'name' => '2026-2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31',
        ])->assertCreated();

        $res->assertJsonPath('data.name', '2026/2027')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.institution_id', $this->inst->id);

        // admin cannot target another institution
        $this->postJson('/api/v1/academic-years', [
            'institution_id' => $this->other->id,
            'name' => '2027/2028', 'start_date' => '2027-09-01', 'end_date' => '2028-07-31',
        ])->assertStatus(422);
    }

    public function test_teacher_cannot_manage_years(): void
    {
        Sanctum::actingAs($this->user('teacher'));
        $this->postJson('/api/v1/academic-years', [
            'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31',
        ])->assertForbidden();

        $y = $this->year($this->inst, '2026/2027');
        $this->postJson("/api/v1/academic-years/{$y->id}/activate")->assertForbidden();
        $this->deleteJson("/api/v1/academic-years/{$y->id}")->assertForbidden();
        $this->getJson('/api/v1/academic-years')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_institution_isolation(): void
    {
        $foreign = $this->year($this->other, '2026/2027');
        Sanctum::actingAs($this->user('admin'));

        $this->getJson("/api/v1/academic-years/{$foreign->id}")->assertForbidden();
        $this->postJson("/api/v1/academic-years/{$foreign->id}/activate")->assertForbidden();
        $this->putJson("/api/v1/academic-years/{$foreign->id}", ['name' => '2026/2027'])->assertForbidden();
        $this->deleteJson("/api/v1/academic-years/{$foreign->id}")->assertForbidden();
        $this->getJson('/api/v1/academic-years')->assertJsonCount(0, 'data');
    }

    public function test_validation_format_dates_and_overlap(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/academic-years', ['name' => '2026/2029', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31'])
            ->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/academic-years', ['name' => '2026/2027', 'start_date' => '2027-09-01', 'end_date' => '2027-07-31'])
            ->assertStatus(422);

        $this->year($this->inst, '2026/2027');
        // duplicate (other separator)
        $this->postJson('/api/v1/academic-years', ['name' => '2026-2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31'])
            ->assertStatus(422)->assertJsonPath('error_code', 'ACADEMIC_YEAR_DUPLICATE');
        // overlapping dates
        $this->postJson('/api/v1/academic-years', ['name' => '2027/2028', 'start_date' => '2027-07-01', 'end_date' => '2028-07-31'])
            ->assertStatus(422)->assertJsonPath('error_code', 'ACADEMIC_YEAR_OVERLAP');
    }

    public function test_only_one_active_year_per_institution_and_activation_closes_previous(): void
    {
        $a = $this->year($this->inst, '2025/2026', 'active');
        $b = $this->year($this->inst, '2026/2027');
        $otherActive = $this->year($this->other, '2025/2026', 'active');
        Sanctum::actingAs($this->user('admin'));

        $this->postJson("/api/v1/academic-years/{$b->id}/activate")->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame('closed', $a->fresh()->status);
        $this->assertSame('active', $b->fresh()->status);
        $this->assertSame('active', $otherActive->fresh()->status, 'other institution untouched');
        $this->assertSame(1, AcademicYear::forInstitution($this->inst->id)->active()->count());

        // DB-level guard: a second active row for the same institution is impossible
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->year($this->inst, '2027/2028', 'active');
    }

    public function test_status_workflow_close_archive_restore(): void
    {
        $y = $this->year($this->inst, '2026/2027', 'active');
        Sanctum::actingAs($this->user('admin'));

        $this->postJson("/api/v1/academic-years/{$y->id}/archive")->assertStatus(422); // must close first
        $this->postJson("/api/v1/academic-years/{$y->id}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson("/api/v1/academic-years/{$y->id}/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->getJson('/api/v1/academic-years')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/academic-years?with_archived=1')->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/academic-years/{$y->id}/unarchive")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->putJson("/api/v1/academic-years/{$y->id}", ['end_date' => '2027-08-15'])->assertStatus(423);
    }

    public function test_cannot_delete_year_with_records_or_active_year(): void
    {
        $teacher = $this->user('teacher');
        $withData = $this->year($this->inst, '2024/2025', 'closed');
        $this->classWithStudents($teacher, $withData, '4AP1', '4AP', 1);
        $active = $this->year($this->inst, '2025/2026', 'active');
        $empty = $this->year($this->inst, '2026/2027');

        Sanctum::actingAs($this->user('admin'));
        $this->deleteJson("/api/v1/academic-years/{$withData->id}")->assertStatus(409)->assertJsonPath('error_code', 'ACADEMIC_YEAR_HAS_RECORDS');
        $this->deleteJson("/api/v1/academic-years/{$active->id}")->assertStatus(409);
        $this->deleteJson("/api/v1/academic-years/{$empty->id}")->assertOk();

        $this->assertDatabaseHas('academic_years', ['id' => $withData->id]);
        $this->assertDatabaseMissing('academic_years', ['id' => $empty->id]);
    }

    // ---------------------------------------------------------------- integration with grades

    public function test_new_class_is_attached_to_active_year_and_legacy_payload_still_works(): void
    {
        $active = $this->year($this->inst, '2025/2026', 'active');
        $teacher = $this->user('teacher');
        Sanctum::actingAs($teacher);

        // legacy client: sends only the dashed string
        $this->postJson('/api/v1/grade-classes', ['name' => 'A', 'academic_year' => '2025-2026'])
            ->assertCreated()->assertJsonPath('data.academic_year_id', $active->id);

        // explicit id
        $this->postJson('/api/v1/grade-classes', ['name' => 'B', 'academic_year_id' => $active->id])
            ->assertCreated()->assertJsonPath('data.academic_year', '2025/2026');

        // legacy filter by dashed or slashed name
        $this->getJson('/api/v1/grade-classes?year=2025-2026')->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/grade-classes?academic_year_id={$active->id}")->assertJsonCount(2, 'data');

        // foreign institution's year is rejected
        $foreign = $this->year($this->other, '2025/2026', 'active');
        $this->postJson('/api/v1/grade-classes', ['name' => 'C', 'academic_year_id' => $foreign->id])->assertForbidden();
    }

    public function test_teacher_without_institution_keeps_legacy_behaviour(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        Sanctum::actingAs($teacher);

        $this->postJson('/api/v1/grade-classes', ['name' => 'Legacy', 'academic_year' => '2025-2026'])
            ->assertCreated()->assertJsonPath('data.academic_year_id', null)->assertJsonPath('data.academic_year', '2025-2026');
    }

    public function test_closed_year_is_read_only_everywhere(): void
    {
        $teacher = $this->user('teacher');
        $closed = $this->year($this->inst, '2024/2025', 'closed');
        $class = $this->classWithStudents($teacher, $closed, 'X', '4AP', 2);
        $student = $class->students()->first();
        Sanctum::actingAs($teacher);

        $this->putJson("/api/v1/grade-students/{$student->id}/grades", ['term' => 1, 'exam' => 15])->assertStatus(423);
        $this->postJson('/api/v1/grades/batch', ['term' => 1, 'grades' => [['student_id' => $student->id, 'exam' => 12]]])->assertStatus(423);
        $this->postJson("/api/v1/grade-classes/{$class->id}/students", ['last_name' => 'N', 'first_name' => 'N'])->assertStatus(423);
        $this->putJson("/api/v1/grade-students/{$student->id}", ['last_name' => 'Z'])->assertStatus(423);
        $this->deleteJson("/api/v1/grade-students/{$student->id}")->assertStatus(423);
        $this->putJson("/api/v1/grade-classes/{$class->id}", ['name' => 'Y'])->assertStatus(423);
        $this->deleteJson("/api/v1/grade-classes/{$class->id}")->assertStatus(423);
        $this->putJson("/api/v1/grade-students/{$student->id}/tracking", ['term' => 1, 'oral_interrogation' => true])->assertStatus(423);
        // delete-all must skip locked classes
        $this->deleteJson('/api/v1/grade-classes')->assertOk()->assertJsonPath('deleted_count', 0);

        $this->assertDatabaseHas('grade_classes', ['id' => $class->id]);
        // reading stays possible
        $this->getJson("/api/v1/grade-classes/{$class->id}/students")->assertOk();
    }

    // ---------------------------------------------------------------- transition

    private function setupTransition(): array
    {
        $teacher = $this->user('teacher');
        $from = $this->year($this->inst, '2025/2026', 'active');
        $to = $this->year($this->inst, '2026/2027');
        $class = $this->classWithStudents($teacher, $from, '4AP1', '4AP', 3);
        // old grades that must survive
        foreach ($class->students as $s) {
            $s->grades()->create(['term' => 1, 'behavior' => 4, 'applications' => 4, 'notebook' => 4, 'assignment' => 10, 'exam' => 12]);
        }

        return [$teacher, $from, $to, $class];
    }

    public function test_preview_lists_students_and_suggests_next_level(): void
    {
        [, $from, $to, $class] = $this->setupTransition();
        Sanctum::actingAs($this->user('admin'));

        $res = $this->getJson("/api/v1/academic-years/{$from->id}/transition/preview?to_year_id={$to->id}")->assertOk();
        $res->assertJsonPath('data.totals.students', 3)
            ->assertJsonPath('data.classes.0.promote_target.grade_level', '5AP')
            ->assertJsonPath('data.classes.0.promote_target.name', '5AP1')
            ->assertJsonPath('data.classes.0.repeat_target.grade_level', '4AP');
        $this->assertSame(0, GradeClass::where('academic_year_id', $to->id)->count(), 'preview must not write');
    }

    public function test_bulk_promotion_with_individual_exceptions_preserves_history(): void
    {
        [$teacher, $from, $to, $class] = $this->setupTransition();
        $students = $class->students;
        $repeater = $students[1];
        $leaver = $students[2];
        Sanctum::actingAs($this->user('admin'));

        $res = $this->postJson("/api/v1/academic-years/{$from->id}/transition", [
            'to_year_id' => $to->id, 'confirm' => true, 'activate_target' => true, 'close_source' => true,
            'classes' => [[
                'class_id' => $class->id,
                'default_action' => 'promote',
                'exceptions' => [
                    ['student_id' => $repeater->id, 'action' => 'repeat', 'note' => 'failed'],
                    ['student_id' => $leaver->id, 'action' => 'leave'],
                ],
            ]],
        ])->assertCreated();

        $res->assertJsonPath('data.summary.promoted', 1)
            ->assertJsonPath('data.summary.repeated', 1)
            ->assertJsonPath('data.summary.left', 1);

        // new year structure
        $promotedClass = GradeClass::where('academic_year_id', $to->id)->where('name', '5AP1')->first();
        $repeatClass = GradeClass::where('academic_year_id', $to->id)->where('name', '4AP1')->first();
        $this->assertNotNull($promotedClass);
        $this->assertNotNull($repeatClass);
        $this->assertSame('5AP', $promotedClass->grade_level);
        $this->assertSame('2026/2027', $promotedClass->academic_year);
        $this->assertSame(1, $promotedClass->students()->count());
        $this->assertSame(1, $repeatClass->students()->count());
        $this->assertSame($students[0]->id, $promotedClass->students()->first()->previous_grade_student_id);

        // history preserved: old class, old students and old grades untouched
        $this->assertSame(3, $class->fresh()->students()->count());
        $this->assertSame(3, DB::table('student_grades')->whereIn('grade_student_id', $students->pluck('id'))->count());
        $this->assertSame(0, DB::table('student_grades')->whereIn('grade_student_id', GradeStudent::whereNotNull('previous_grade_student_id')->pluck('id'))->count(), 'new year starts clean');

        // year statuses switched atomically
        $this->assertSame('active', $to->fresh()->status);
        $this->assertSame('closed', $from->fresh()->status);

        // audit trail
        $this->assertDatabaseCount('student_promotions', 3);
        $this->assertDatabaseHas('student_promotions', ['source_student_id' => $repeater->id, 'outcome' => 'repeated', 'note' => 'failed']);
        $this->assertDatabaseHas('student_promotions', ['source_student_id' => $leaver->id, 'outcome' => 'left', 'target_student_id' => null]);

        // old year is now read-only, new year writable
        Sanctum::actingAs($teacher);
        $this->putJson("/api/v1/grade-students/{$students[0]->id}/grades", ['term' => 1, 'exam' => 1])->assertStatus(423);
        $newStudent = $promotedClass->students()->first();
        $this->putJson("/api/v1/grade-students/{$newStudent->id}/grades", ['term' => 1, 'exam' => 18])->assertOk();
    }

    public function test_rerunning_a_transition_never_duplicates_enrollments(): void
    {
        [, $from, $to, $class] = $this->setupTransition();
        Sanctum::actingAs($this->user('admin'));
        $payload = ['to_year_id' => $to->id, 'confirm' => true, 'classes' => [['class_id' => $class->id]]];

        $this->postJson("/api/v1/academic-years/{$from->id}/transition", $payload)->assertCreated()->assertJsonPath('data.summary.promoted', 3);
        $this->postJson("/api/v1/academic-years/{$from->id}/transition", $payload)->assertCreated()
            ->assertJsonPath('data.summary.promoted', 0)->assertJsonPath('data.summary.skipped', 3);

        $this->assertSame(3, GradeStudent::whereNotNull('previous_grade_student_id')->count());
        $this->assertSame(1, GradeClass::where('academic_year_id', $to->id)->count(), 'target class reused, not duplicated');
    }

    public function test_duplicate_student_number_in_existing_target_class_is_skipped(): void
    {
        [$teacher, $from, $to, $class] = $this->setupTransition();
        $existing = GradeClass::create([
            'user_id' => $teacher->id, 'name' => '5AP1', 'grade_level' => '5AP', 'academic_year' => $to->name, 'academic_year_id' => $to->id,
        ]);
        $existing->students()->create(['student_number' => 'S1', 'last_name' => 'Dup', 'first_name' => 'Dup', 'sort_order' => 1]);

        Sanctum::actingAs($this->user('admin'));
        $this->postJson("/api/v1/academic-years/{$from->id}/transition", [
            'to_year_id' => $to->id, 'confirm' => true,
            'classes' => [['class_id' => $class->id, 'promote_target' => ['class_id' => $existing->id]]],
        ])->assertCreated()->assertJsonPath('data.summary.promoted', 2)->assertJsonPath('data.summary.skipped', 1);

        $this->assertSame(3, $existing->students()->count());
    }

    public function test_final_level_graduates_by_default(): void
    {
        $teacher = $this->user('teacher');
        $from = $this->year($this->inst, '2025/2026', 'active');
        $to = $this->year($this->inst, '2026/2027');
        $class = $this->classWithStudents($teacher, $from, '5AP1', '5AP', 2);
        Sanctum::actingAs($this->user('admin'));

        $this->postJson("/api/v1/academic-years/{$from->id}/transition", [
            'to_year_id' => $to->id, 'confirm' => true, 'classes' => [['class_id' => $class->id]],
        ])->assertCreated()->assertJsonPath('data.summary.graduated', 2);

        $this->assertSame(0, GradeStudent::whereNotNull('previous_grade_student_id')->count());
    }

    public function test_transition_validation_and_authorization(): void
    {
        [$teacher, $from, $to, $class] = $this->setupTransition();
        $otherTeacher = $this->user('teacher');
        $otherClass = $this->classWithStudents($otherTeacher, $from, '3AP1', '3AP', 1);
        $payload = ['to_year_id' => $to->id, 'confirm' => true, 'classes' => [['class_id' => $class->id]]];

        // confirmation required
        Sanctum::actingAs($this->user('admin'));
        $this->postJson("/api/v1/academic-years/{$from->id}/transition", ['confirm' => false] + $payload)->assertStatus(422);

        // other institution
        Sanctum::actingAs($this->user('admin', $this->other));
        $this->postJson("/api/v1/academic-years/{$from->id}/transition", $payload)->assertForbidden();

        // teacher: only own classes, cannot switch years
        Sanctum::actingAs($teacher);
        $this->postJson("/api/v1/academic-years/{$from->id}/transition", ['to_year_id' => $to->id, 'confirm' => true, 'classes' => [['class_id' => $otherClass->id]]])
            ->assertStatus(422)->assertJsonPath('error_code', 'TRANSITION_INVALID_CLASS');
        $this->postJson("/api/v1/academic-years/{$from->id}/transition", $payload + ['activate_target' => true])
            ->assertForbidden();
        $this->assertSame('draft', $to->fresh()->status);
        $this->postJson("/api/v1/academic-years/{$from->id}/transition", $payload)->assertCreated();

        // wrong direction / draft source
        Sanctum::actingAs($this->user('admin'));
        $this->getJson("/api/v1/academic-years/{$to->id}/transition/preview?to_year_id={$from->id}")->assertStatus(422);
    }

    public function test_failed_transition_rolls_back_completely(): void
    {
        [, $from, $to, $class] = $this->setupTransition();
        $stranger = $this->user('teacher'); // target class owned by another teacher -> invalid
        $foreignTarget = GradeClass::create([
            'user_id' => $stranger->id, 'name' => 'T', 'academic_year' => $to->name, 'academic_year_id' => $to->id,
        ]);
        Sanctum::actingAs($this->user('admin'));

        $this->postJson("/api/v1/academic-years/{$from->id}/transition", [
            'to_year_id' => $to->id, 'confirm' => true,
            'classes' => [['class_id' => $class->id, 'promote_target' => ['class_id' => $foreignTarget->id]]],
        ])->assertStatus(422)->assertJsonPath('error_code', 'TRANSITION_INVALID_TARGET');

        $this->assertDatabaseCount('academic_year_transitions', 0);
        $this->assertDatabaseCount('student_promotions', 0);
        $this->assertSame(0, GradeStudent::whereNotNull('previous_grade_student_id')->count());
    }

    // ---------------------------------------------------------------- migration safety

    public function test_backfill_migration_links_legacy_classes_without_touching_data(): void
    {
        $teacher = $this->user('teacher');
        $orphan = User::factory()->create(['role' => 'teacher', 'status' => 'active']); // no institution
        $a = GradeClass::create(['user_id' => $teacher->id, 'name' => 'L1', 'academic_year' => '2024-2025']);
        $b = GradeClass::create(['user_id' => $teacher->id, 'name' => 'L2', 'academic_year' => '2025-2026']);
        $c = GradeClass::create(['user_id' => $orphan->id, 'name' => 'L3', 'academic_year' => '2025-2026']);
        $d = GradeClass::create(['user_id' => $teacher->id, 'name' => 'L4', 'academic_year' => 'weird']);

        $migration = require database_path('migrations/2026_12_27_160300_backfill_academic_years_from_grade_classes.php');
        $migration->up();
        $migration->up(); // idempotent

        $this->assertSame(2, AcademicYear::forInstitution($this->inst->id)->count());
        $this->assertNotNull($a->fresh()->academic_year_id);
        $this->assertNotNull($b->fresh()->academic_year_id);
        $this->assertNull($c->fresh()->academic_year_id);
        $this->assertNull($d->fresh()->academic_year_id);
        // legacy strings untouched
        $this->assertSame('2024-2025', $a->fresh()->academic_year);
        // exactly one active year (the latest started one) and the older one closed
        $this->assertSame(1, AcademicYear::forInstitution($this->inst->id)->active()->count());
        $this->assertSame('closed', AcademicYear::forInstitution($this->inst->id)->where('name', '2024/2025')->value('status'));
    }
}
