<?php

namespace Tests\Feature;

use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\User;
use App\Services\AI\Contracts\AiProviderInterface;
use App\Services\AI\Contracts\AiResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiTeacherAssistantTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private GradeStudent $student;

    private array $capturedPrompts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $class = GradeClass::create(['user_id' => $this->teacher->id, 'name' => '3AM1', 'subject' => 'Mathematics', 'grade_level' => '3AM', 'academic_year' => '2026/2027']);
        $this->student = $class->students()->create([
            'student_number' => 'SECRET-999',
            'first_name' => 'SensitiveFirstName',
            'last_name' => 'SensitiveLastName',
            'date_of_birth' => '2012-05-01',
            'sort_order' => 1,
        ]);

        // Bind a fake provider to test orchestration, PII stripping, quotas, and approvals
        $this->app->bind(AiProviderInterface::class, function () {
            $test = $this;

            return new class($test) implements AiProviderInterface
            {
                public function __construct(private AiTeacherAssistantTest $test) {}

                public function name(): string
                {
                    return 'fake-ai';
                }

                public function model(): string
                {
                    return 'fake-model-v1';
                }

                public function isConfigured(): bool
                {
                    return true;
                }

                public function generateJson(string $systemPrompt, string $userPrompt): AiResponse
                {
                    $this->test->recordPrompt($systemPrompt, $userPrompt);

                    return new AiResponse(
                        data: [
                            'learning_objectives' => ['Objective 1'],
                            'teaching_activities' => [['phase' => 'Discovery', 'duration_minutes' => 15, 'activity' => 'Group task', 'teacher_role' => 'Guide', 'student_role' => 'Solve']],
                            'integration_situation' => 'Real-world problem draft',
                            'evaluation_methods' => ['Exit ticket'],
                            'materials_needed' => ['Board'],
                        ],
                        provider: 'fake-ai',
                        model: 'fake-model-v1',
                        promptTokens: 120,
                        completionTokens: 200,
                    );
                }
            };
        });
    }

    public function recordPrompt(string $system, string $user): void
    {
        $this->capturedPrompts[] = ['system' => $system, 'user' => $user];
    }

    public function test_only_teachers_can_use_ai_assistant(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'student', 'status' => 'active']));
        $this->getJson('/api/v1/ai-assistant/usage')->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'parent', 'status' => 'active']));
        $this->postJson('/api/v1/ai-assistant/lesson-preparation', ['subject' => 'Math', 'level' => '3AM', 'topic' => 'Fractions'])->assertForbidden();
    }

    public function test_lesson_prep_edit_approve_and_save_flow(): void
    {
        Sanctum::actingAs($this->teacher);

        $res = $this->postJson('/api/v1/ai-assistant/lesson-preparation', [
            'subject' => 'Mathematics',
            'level' => '3AM',
            'topic' => 'Pythagorean Theorem',
            'duration_minutes' => 45,
            'language' => 'en',
        ])->assertCreated();

        $res->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.is_ai_generated', true)
            ->assertJsonPath('data.requires_teacher_approval', true);

        $id = $res->json('data.id');

        // Cannot save unapproved draft to LessonPreparation
        $this->postJson("/api/v1/ai-assistant/generations/{$id}/save-lesson-prep")->assertStatus(422);

        // Teacher edits and approves
        $this->patchJson("/api/v1/ai-assistant/generations/{$id}", [
            'edited_content' => ['learning_objectives' => ['Teacher-edited objective'], 'integration_situation' => 'Edited situation'],
        ])->assertOk()->assertJsonPath('data.content.learning_objectives.0', 'Teacher-edited objective');

        $this->postJson("/api/v1/ai-assistant/generations/{$id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.requires_teacher_approval', false);

        // Now save to LessonPreparation
        $this->postJson("/api/v1/ai-assistant/generations/{$id}/save-lesson-prep")
            ->assertCreated();
        $this->assertDatabaseHas('lesson_preparations', ['teacher_id' => $this->teacher->id, 'lesson_number' => 'Pythagorean Theorem']);
    }

    public function test_student_analysis_strips_all_pii_and_checks_ownership(): void
    {
        // Foreign teacher cannot analyze
        Sanctum::actingAs(User::factory()->create(['role' => 'teacher', 'status' => 'active']));
        $this->postJson('/api/v1/ai-assistant/student-analysis', ['grade_student_id' => $this->student->id])->assertForbidden();

        // Owner teacher can analyze, and zero PII leaves the server
        Sanctum::actingAs($this->teacher);
        $this->postJson('/api/v1/ai-assistant/student-analysis', [
            'grade_student_id' => $this->student->id,
            'language' => 'fr',
        ])->assertCreated();

        $sent = $this->capturedPrompts[0]['user'];
        $this->assertStringNotContainsString('SensitiveFirstName', $sent);
        $this->assertStringNotContainsString('SensitiveLastName', $sent);
        $this->assertStringNotContainsString('SECRET-999', $sent);
        $this->assertStringNotContainsString('2012-05-01', $sent);
        $this->assertStringContainsString('Anonymized Student', $sent);
    }

    public function test_daily_usage_quota_is_enforced(): void
    {
        config(['ai.daily_limit_per_teacher' => 1]);
        Sanctum::actingAs($this->teacher);

        $this->postJson('/api/v1/ai-assistant/assessment', [
            'subject' => 'Math',
            'level' => '3AM',
            'topic' => 'Algebra',
            'assessment_type' => 'quiz',
            'question_types' => ['mcq'],
        ])->assertCreated();

        $this->getJson('/api/v1/ai-assistant/usage')->assertOk()->assertJsonPath('data.remaining_today', 0);

        $this->postJson('/api/v1/ai-assistant/assessment', [
            'subject' => 'Math',
            'level' => '3AM',
            'topic' => 'Algebra 2',
            'assessment_type' => 'quiz',
            'question_types' => ['mcq'],
        ])->assertStatus(429)->assertJsonPath('error_code', 'AI_DAILY_LIMIT_REACHED');
    }
}
