<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\Institution;
use App\Models\Level;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompetencyTrackingTest extends TestCase
{
    use RefreshDatabase;

    private Institution $inst;

    private Institution $other;

    private Subject $subject;

    private Level $level;

    private User $admin;

    private User $teacher;

    private AcademicYear $year;

    private GradeClass $class;

    private GradeStudent $s1;

    private GradeStudent $s2;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('wilayas')->insert(['id' => 1, 'code' => '16', 'name' => 'Alger', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('municipalities')->insert(['id' => 1, 'wilaya_id' => 1, 'name' => 'Centre', 'created_at' => now(), 'updated_at' => now()]);

        $this->inst = Institution::factory()->create();
        $this->other = Institution::factory()->create();
        $this->subject = Subject::create(['name' => 'Mathematics', 'name_ar' => 'الرياضيات']);
        $this->level = Level::create(['name' => '1AM', 'name_ar' => 'الأولى متوسط']);

        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'institution_id' => $this->inst->id]);
        $this->teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->inst->id]);

        $this->year = AcademicYear::create([
            'institution_id' => $this->inst->id,
            'name' => '2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-07-31',
            'status' => 'active',
        ]);

        $this->class = GradeClass::create([
            'user_id' => $this->teacher->id,
            'name' => '1AM1',
            'subject' => 'Mathematics',
            'grade_level' => '1AM',
            'academic_year' => $this->year->name,
            'academic_year_id' => $this->year->id,
        ]);

        $this->s1 = $this->class->students()->create(['student_number' => '101', 'first_name' => 'Amine', 'last_name' => 'Ali', 'sort_order' => 1]);
        $this->s2 = $this->class->students()->create(['student_number' => '102', 'first_name' => 'Sara', 'last_name' => 'Ben', 'sort_order' => 2]);
    }

    private function seedCompetency(): int
    {
        Sanctum::actingAs($this->admin);
        $domainId = $this->postJson('/api/v1/learning-domains', [
            'subject_id' => $this->subject->id,
            'level_id' => $this->level->id,
            'name' => 'Numbers & Operations',
            'name_ar' => 'الأعداد والحساب',
        ])->assertCreated()->json('data.id');

        $compId = $this->postJson('/api/v1/competencies', [
            'learning_domain_id' => $domainId,
            'code' => 'M1-C1',
            'title' => 'Solve linear problems',
            'title_ar' => 'حل مشكلات متعلقة بالأعداد',
        ])->assertCreated()->json('data.id');

        $objId = $this->postJson("/api/v1/competencies/{$compId}/objectives", [
            'title' => 'Use fractions',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/competencies/{$compId}/criteria", [
            'competency_objective_id' => $objId,
            'title' => 'Simplifies fractions correctly',
        ])->assertCreated();

        return $compId;
    }

    public function test_admin_configures_framework_and_teacher_cannot_modify_it(): void
    {
        $compId = $this->seedCompetency();

        // Teacher can view but cannot create/modify
        Sanctum::actingAs($this->teacher);
        $this->getJson('/api/v1/learning-domains')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/competencies/{$compId}")->assertOk()
            ->assertJsonCount(1, 'data.objectives')
            ->assertJsonCount(1, 'data.criteria');

        $this->postJson('/api/v1/learning-domains', [
            'subject_id' => $this->subject->id,
            'level_id' => $this->level->id,
            'name' => 'Unauthorized',
        ])->assertForbidden();

        // Foreign institution admin cannot see or edit
        $foreignAdmin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'institution_id' => $this->other->id]);
        Sanctum::actingAs($foreignAdmin);
        $this->getJson('/api/v1/learning-domains')->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson("/api/v1/competencies/{$compId}")->assertForbidden();
    }

    public function test_bulk_evaluation_with_audit_trail_and_locked_year_guard(): void
    {
        $compId = $this->seedCompetency();
        Sanctum::actingAs($this->teacher);

        // Initial bulk evaluation
        $this->postJson("/api/v1/grade-classes/{$this->class->id}/competency-evaluations/bulk", [
            'competency_id' => $compId,
            'term' => 1,
            'evaluations' => [
                ['grade_student_id' => $this->s1->id, 'level' => 'non_acquired', 'observation' => 'Needs practice'],
                ['grade_student_id' => $this->s2->id, 'level' => 'mastered', 'observation' => 'Excellent'],
            ],
        ])->assertOk()->assertJsonPath('saved_count', 2);

        $evalList = $this->getJson("/api/v1/grade-classes/{$this->class->id}/competency-evaluations?competency_id={$compId}&term=1")
            ->assertOk();
        $evalId1 = $evalList->json('data.0.evaluation.id');
        $this->assertSame('non_acquired', $evalList->json('data.0.evaluation.level'));

        // Edit evaluation -> creates audit trail
        $this->postJson("/api/v1/grade-classes/{$this->class->id}/competency-evaluations/bulk", [
            'competency_id' => $compId,
            'term' => 1,
            'reason' => 'Re-evaluated after oral check',
            'evaluations' => [
                ['grade_student_id' => $this->s1->id, 'level' => 'in_progress', 'observation' => 'Improving'],
            ],
        ])->assertOk();

        $audits = $this->getJson("/api/v1/competency-evaluations/{$evalId1}/audits")->assertOk();
        $audits->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.previous_level', 'non_acquired')
            ->assertJsonPath('data.0.new_level', 'in_progress')
            ->assertJsonPath('data.0.reason', 'Re-evaluated after oral check');

        // Closed year blocks writes
        $this->year->update(['status' => 'closed']);
        $this->postJson("/api/v1/grade-classes/{$this->class->id}/competency-evaluations/bulk", [
            'competency_id' => $compId,
            'term' => 1,
            'evaluations' => [
                ['grade_student_id' => $this->s1->id, 'level' => 'acquired'],
            ],
        ])->assertStatus(423);
    }

    public function test_student_progress_and_class_analytics(): void
    {
        $compId = $this->seedCompetency();
        Sanctum::actingAs($this->teacher);

        // Term 1: s1 non_acquired, s2 in_progress -> 0% acquired -> low acquisition
        $this->postJson("/api/v1/grade-classes/{$this->class->id}/competency-evaluations/bulk", [
            'competency_id' => $compId,
            'term' => 1,
            'evaluations' => [
                ['grade_student_id' => $this->s1->id, 'level' => 'non_acquired'],
                ['grade_student_id' => $this->s2->id, 'level' => 'in_progress'],
            ],
        ])->assertOk();

        // Term 2: s1 acquired
        $this->postJson("/api/v1/grade-classes/{$this->class->id}/competency-evaluations/bulk", [
            'competency_id' => $compId,
            'term' => 2,
            'evaluations' => [
                ['grade_student_id' => $this->s1->id, 'level' => 'acquired'],
                ['grade_student_id' => $this->s2->id, 'level' => 'mastered'],
            ],
        ])->assertOk();

        // Student progress shows progression over time
        $progress = $this->getJson("/api/v1/grade-students/{$this->s1->id}/competency-progress")->assertOk();
        $progress->assertJsonPath('data.summary.total_evaluated', 1)
            ->assertJsonPath('data.summary.acquired', 1)
            ->assertJsonCount(2, 'data.competencies.0.history');

        // Analytics for term 1 flags low acquisition & both students needing remediation
        $analyticsT1 = $this->getJson("/api/v1/grade-classes/{$this->class->id}/competency-analytics?term=1")->assertOk();
        $analyticsT1->assertJsonPath('data.summary.low_acquisition_count', 1)
            ->assertJsonPath('data.summary.students_needing_remediation', 2)
            ->assertJsonPath('data.competencies.0.acquisition_rate', 0);

        // Analytics for term 2 shows 100% acquisition
        $analyticsT2 = $this->getJson("/api/v1/grade-classes/{$this->class->id}/competency-analytics?term=2")->assertOk();
        $analyticsT2->assertJsonPath('data.summary.low_acquisition_count', 0)
            ->assertJsonPath('data.summary.students_needing_remediation', 0)
            ->assertJsonPath('data.competencies.0.acquisition_rate', 100);
    }

    public function test_remediation_activity_tracks_post_remediation_progress_and_audits(): void
    {
        $compId = $this->seedCompetency();
        Sanctum::actingAs($this->teacher);

        $this->postJson("/api/v1/grade-classes/{$this->class->id}/competency-evaluations/bulk", [
            'competency_id' => $compId,
            'term' => 1,
            'evaluations' => [
                ['grade_student_id' => $this->s1->id, 'level' => 'non_acquired'],
            ],
        ])->assertOk();

        $remId = $this->postJson("/api/v1/grade-classes/{$this->class->id}/remediations", [
            'competency_id' => $compId,
            'title' => 'Extra Fractions Workshop',
            'activity_date' => '2026-11-15',
            'student_ids' => [$this->s1->id],
        ])->assertCreated()->json('data.id');

        // Update progress after remediation + sync to term 1
        $this->patchJson("/api/v1/remediations/{$remId}/students/{$this->s1->id}", [
            'post_level' => 'acquired',
            'completed' => true,
            'notes' => 'Mastered fraction simplification',
            'term' => 1,
        ])->assertOk()->assertJsonPath('data.post_level', 'acquired');

        // Evaluation updated with audit trail
        $eval = $this->getJson("/api/v1/grade-classes/{$this->class->id}/competency-evaluations?competency_id={$compId}&term=1")
            ->assertOk();
        $this->assertSame('acquired', $eval->json('data.0.evaluation.level'));
        $evalId = $eval->json('data.0.evaluation.id');

        $this->getJson("/api/v1/competency-evaluations/{$evalId}/audits")
            ->assertOk()
            ->assertJsonPath('data.0.new_level', 'acquired')
            ->assertJsonPath('data.0.reason', 'Post-remediation (Extra Fractions Workshop)');
    }
}
