<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\GradeClass;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GradeManagementAuditTest extends TestCase
{
    use RefreshDatabase;

    private Institution $inst;

    private User $admin;

    private User $teacher;

    private GradeClass $class;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('wilayas')->insert(['id' => 1, 'code' => '16', 'name' => 'Alger', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('municipalities')->insert(['id' => 1, 'wilaya_id' => 1, 'name' => 'Centre', 'created_at' => now(), 'updated_at' => now()]);

        $this->inst = Institution::factory()->create();
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'institution_id' => $this->inst->id]);
        $this->teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'institution_id' => $this->inst->id]);

        $year = AcademicYear::create([
            'institution_id' => $this->inst->id,
            'name' => '2026/2027',
            'start_date' => '2026-09-01',
            'end_date' => '2027-07-31',
            'status' => 'active',
        ]);

        $this->class = GradeClass::create([
            'user_id' => $this->teacher->id,
            'name' => '4AM1',
            'subject' => 'Physics',
            'grade_level' => '4AM',
            'coefficient' => 2.0,
            'academic_year' => $year->name,
            'academic_year_id' => $year->id,
        ]);
    }

    public function test_grading_rules_validation_and_weighted_calculations(): void
    {
        Sanctum::actingAs($this->teacher);
        $this->putJson('/api/v1/grading-rules', [
            'continuous_weight' => 1, 'assignment_weight' => 1, 'exam_weight' => 2,
            'passing_threshold' => 10, 'allow_class_ranking' => true,
        ])->assertForbidden();

        Sanctum::actingAs($this->admin);
        // Reject all-zero weights
        $this->putJson('/api/v1/grading-rules', [
            'continuous_weight' => 0, 'assignment_weight' => 0, 'exam_weight' => 0,
            'passing_threshold' => 10, 'allow_class_ranking' => true,
        ])->assertStatus(422);

        // Configure 1:1:2 weighting (exam counts double)
        $this->putJson('/api/v1/grading-rules', [
            'continuous_weight' => 1, 'assignment_weight' => 1, 'exam_weight' => 2,
            'passing_threshold' => 10, 'allow_class_ranking' => true,
        ])->assertOk();

        $s1 = $this->class->students()->create(['first_name' => 'A', 'last_name' => 'One', 'sort_order' => 1]);
        $s2 = $this->class->students()->create(['first_name' => 'B', 'last_name' => 'Two', 'sort_order' => 2]);

        Sanctum::actingAs($this->teacher);
        $this->postJson('/api/v1/grades/batch', [
            'term' => 1,
            'reason' => 'Term 1 entry',
            'grades' => [
                ['student_id' => $s1->id, 'behavior' => 5, 'applications' => 5, 'notebook' => 5, 'assignment' => 10, 'exam' => 16],
                ['student_id' => $s2->id, 'behavior' => 5, 'applications' => 5, 'notebook' => 5, 'assignment' => 12, 'exam' => 18],
            ],
        ])->assertOk()->assertJsonPath('updated', 2);

        // s1: CA=20, (20*1 + 10*1 + 16*2)/4 = 62/4 = 15.5
        // s2: CA=20, (20*1 + 12*1 + 18*2)/4 = 68/4 = 17.0
        $sheet = $this->getJson("/api/v1/grade-classes/{$this->class->id}/students?term=1")->assertOk();
        $sheet->assertJsonPath('data.0.continuous_assessment', 20)
            ->assertJsonPath('data.0.final_average', 15.5)
            ->assertJsonPath('data.1.final_average', 17);

        // Class report ranks s2 #1, s1 #2
        $report = $this->getJson("/api/v1/grade-classes/{$this->class->id}/report")->assertOk();
        $report->assertJsonPath('data.students.0.rank', 2)
            ->assertJsonPath('data.students.1.rank', 1)
            ->assertJsonPath('data.class.coefficient', 2);

        // Disable ranking -> rank becomes null
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/v1/grading-rules', [
            'continuous_weight' => 1, 'assignment_weight' => 1, 'exam_weight' => 2,
            'passing_threshold' => 10, 'allow_class_ranking' => false,
        ])->assertOk();
        Sanctum::actingAs($this->teacher);
        $this->getJson("/api/v1/grade-classes/{$this->class->id}/report")->assertOk()
            ->assertJsonPath('data.students.0.rank', null);
    }

    public function test_grade_modifications_record_audit_trail_with_user_and_timestamp(): void
    {
        $s1 = $this->class->students()->create(['first_name' => 'A', 'last_name' => 'One', 'sort_order' => 1]);
        Sanctum::actingAs($this->teacher);

        $this->putJson("/api/v1/grade-students/{$s1->id}/grades", [
            'term' => 1,
            'exam' => 14,
            'reason' => 'Initial mark',
        ])->assertOk();

        $this->putJson("/api/v1/grade-students/{$s1->id}/grades", [
            'term' => 1,
            'exam' => 16.5,
            'reason' => 'Recount correction',
        ])->assertOk();

        $audits = $this->getJson("/api/v1/grade-students/{$s1->id}/grade-audits?term=1")->assertOk();
        $audits->assertJsonPath('data.0.field', 'exam')
            ->assertJsonPath('data.0.previous_value', 14)
            ->assertJsonPath('data.0.new_value', 16.5)
            ->assertJsonPath('data.0.reason', 'Recount correction')
            ->assertJsonPath('data.0.changed_by', $this->teacher->name);
    }
}
