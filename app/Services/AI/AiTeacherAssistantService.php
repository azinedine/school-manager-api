<?php

namespace App\Services\AI;

use App\Models\AiGeneration;
use App\Models\Competency;
use App\Models\GradeStudent;
use App\Models\LessonPreparation;
use App\Models\User;
use App\Services\AI\Contracts\AiProviderInterface;
use App\Services\CompetencyEvaluationService;
use App\Services\StudentProfileService;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Orchestrates AI Teacher Assistant generation with:
 *  - Daily usage quotas per teacher
 *  - Strict PII anonymization before any external call
 *  - Non-negotiable pedagogical guardrails (no auto-grading, no disciplinary decisions,
 *    no invented official curriculum, teacher approval required)
 *  - Persistent audit/draft logging in ai_generations
 */
class AiTeacherAssistantService
{
    private const BASE_GUARDRAILS = <<<'PROMPT'
You are an AI pedagogical assistant supporting a school teacher.
STRICT RULES:
1. Respond ONLY with valid JSON matching the requested schema.
2. Never assign numerical grades or calculate final student marks.
3. Never suggest, recommend, or generate disciplinary sanctions or decisions.
4. Never invent official Algerian Ministry of Education curriculum codes, decree numbers, or official syllabus mandates. If verified curriculum context is provided, reference only that; otherwise label all suggestions clearly as teacher-reviewable drafts.
5. Keep all suggestions constructive, evidence-based, and pedagogical.
PROMPT;

    public function __construct(
        private AiProviderInterface $provider,
        private StudentProfileService $profiles,
        private CompetencyEvaluationService $competencies,
    ) {}

    public function usage(User $teacher): array
    {
        $limit = (int) config('ai.daily_limit_per_teacher', 30);
        $usedToday = AiGeneration::where('user_id', $teacher->id)
            ->where('status', '!=', AiGeneration::STATUS_FAILED)
            ->whereDate('created_at', now()->toDateString())
            ->count();

        return [
            'enabled' => (bool) config('ai.enabled', true),
            'configured' => $this->provider->isConfigured(),
            'provider' => $this->provider->name(),
            'model' => $this->provider->model(),
            'daily_limit' => $limit,
            'used_today' => $usedToday,
            'remaining_today' => max(0, $limit - $usedToday),
        ];
    }

    public function generateLessonPreparation(User $teacher, array $input): AiGeneration
    {
        $lang = $input['language'] ?? 'ar';
        $verifiedContext = $this->verifiedCompetencyContext($input['competency_id'] ?? null);

        $system = self::BASE_GUARDRAILS."\nRespond in language: {$lang}. Return JSON with keys: "
            .'learning_objectives (string[]), teaching_activities (array of {phase, duration_minutes, activity, teacher_role, student_role}), '
            .'integration_situation (string), evaluation_methods (string[]), materials_needed (string[]).';

        $userPrompt = json_encode([
            'task' => 'Generate a lesson preparation draft for teacher review.',
            'subject' => $input['subject'],
            'level' => $input['level'],
            'topic' => $input['topic'],
            'domain' => '',
            'learning_unit' => $input['learning_unit'] ?? '',
            'knowledge_resource' => $input['topic'] ?? '',
            'duration_minutes' => $input['duration_minutes'] ?? 45,
            'verified_curriculum_competency' => $verifiedContext,
        ], JSON_UNESCAPED_UNICODE);

        return $this->runGeneration($teacher, AiGeneration::FEATURE_LESSON_PREP, $lang, $input, $system, $userPrompt);
    }

    public function generateAssessment(User $teacher, array $input): AiGeneration
    {
        $lang = $input['language'] ?? 'ar';
        $system = self::BASE_GUARDRAILS."\nRespond in language: {$lang}. Return JSON with keys: "
            .'title (string), instructions (string), questions (array of {number, type, prompt, options (string[]|null), suggested_points (number)}), '
            .'answer_key (array of {number, answer}), grading_rubric (array of {criterion, points, description}).';

        $userPrompt = json_encode([
            'task' => 'Generate an editable assessment draft with answer key and rubric.',
            'subject' => $input['subject'],
            'level' => $input['level'],
            'topic' => $input['topic'],
            'assessment_type' => $input['assessment_type'],
            'question_types' => $input['question_types'],
            'difficulty' => $input['difficulty'] ?? 'mixed',
            'question_count' => $input['question_count'] ?? 5,
        ], JSON_UNESCAPED_UNICODE);

        return $this->runGeneration($teacher, AiGeneration::FEATURE_ASSESSMENT, $lang, $input, $system, $userPrompt);
    }

    public function generateEducationalContent(User $teacher, array $input): AiGeneration
    {
        $lang = $input['language'] ?? 'ar';
        $verifiedContext = $this->verifiedCompetencyContext($input['competency_id'] ?? null);

        $system = self::BASE_GUARDRAILS."\nRespond in language: {$lang}. Return JSON with keys: "
            .'title (string), content_type (string), exercises (array of {number, tier, prompt, hints (string[]), expected_solution}), '
            .'remediation_notes (string).';

        $userPrompt = json_encode([
            'task' => 'Generate educational exercises or remediation activities.',
            'subject' => $input['subject'],
            'level' => $input['level'],
            'topic' => $input['topic'],
            'content_type' => $input['content_type'],
            'target_group' => $input['target_group'] ?? 'mixed',
            'verified_curriculum_competency' => $verifiedContext,
        ], JSON_UNESCAPED_UNICODE);

        return $this->runGeneration($teacher, AiGeneration::FEATURE_EDUCATIONAL_CONTENT, $lang, $input, $system, $userPrompt);
    }

    /**
     * Analyze a student's authorized academic & competency records.
     * All personally identifiable information (name, student_number, DOB) is stripped before sending.
     */
    public function analyzeStudent(User $teacher, GradeStudent $student, string $language = 'ar'): AiGeneration
    {
        $academics = $this->profiles->academics($student);
        $attendance = $this->profiles->attendance($teacher, $student)['summary'];
        $compProgress = $this->competencies->studentProgress($student);

        // Anonymized payload — zero PII leaves the server
        $anonymizedRecord = [
            'student_alias' => 'Anonymized Student',
            'grade_level' => $student->gradeClass->grade_level,
            'subject' => $student->gradeClass->subject,
            'attendance_summary' => $attendance,
            'enrollments' => collect($academics['enrollments'])->map(fn ($e) => [
                'academic_year' => $e['academic_year']['name'],
                'year_average' => $e['year_average'],
                'terms' => collect($e['terms'])->where('has_results', true)->map(fn ($t) => [
                    'term' => $t['term'],
                    'continuous_assessment' => $t['continuous_assessment'],
                    'assignment' => $t['assignment'],
                    'exam' => $t['exam'],
                    'average' => $t['average'],
                ])->values()->all(),
            ])->all(),
            'competency_summary' => $compProgress['summary'],
            'competency_difficulties' => collect($compProgress['difficulties'])->map(fn ($d) => [
                'title' => $d['competency']['title'],
                'latest_level' => $d['latest_level'],
            ])->all(),
        ];

        $system = self::BASE_GUARDRAILS."\nRespond in language: {$language}. Analyze ONLY the provided anonymized academic data. "
            .'Do NOT assign grades or recommend disciplinary measures. Return JSON with keys: '
            .'strengths (string[]), learning_gaps (string[]), evidence_based_observations (string[]), pedagogical_interventions (string[]).';

        $userPrompt = json_encode([
            'task' => 'Provide an evidence-based pedagogical analysis for teacher review.',
            'anonymized_student_data' => $anonymizedRecord,
        ], JSON_UNESCAPED_UNICODE);

        $safeInput = [
            'grade_student_id' => $student->id,
            'anonymized' => true,
            'language' => $language,
        ];

        return $this->runGeneration($teacher, AiGeneration::FEATURE_STUDENT_ANALYSIS, $language, $safeInput, $system, $userPrompt);
    }

    public function saveAsLessonPreparation(User $teacher, AiGeneration $generation): LessonPreparation
    {
        abort_if($generation->feature !== AiGeneration::FEATURE_LESSON_PREP, 422, 'Only lesson preparation drafts can be saved as lesson preparations.');
        abort_if($generation->status !== AiGeneration::STATUS_APPROVED, 422, 'Please approve the AI draft before saving it to Lesson Preparations.');

        $content = $generation->edited_content ?? $generation->generated_content ?? [];
        $input = $generation->input_params ?? [];

        return LessonPreparation::create([
            'teacher_id' => $teacher->id,
            'lesson_number' => $input['topic'] ?? 'AI Draft',
            'subject' => $input['subject'] ?? 'General',
            'level' => $input['level'] ?? '1AM',
            'date' => now()->toDateString(),
            'duration_minutes' => (int) ($input['duration_minutes'] ?? 45),
            'domain' => '',
            'learning_unit' => $input['learning_unit'] ?? '',
            'knowledge_resource' => $input['topic'] ?? '',
            'learning_objectives' => $content['learning_objectives'] ?? [],
            'description' => $content['integration_situation'] ?? null,
            'resources_needed' => $content['materials_needed'] ?? [],
            'assessment_methods' => $content['evaluation_methods'] ?? [],
            'activities' => $content['teaching_activities'] ?? [],
            'notes' => 'Created from AI Teacher Assistant draft #'.$generation->id.' (teacher-approved).',
            'status' => 'draft',
        ]);
    }

    private function runGeneration(
        User $teacher,
        string $feature,
        string $language,
        array $inputParams,
        string $systemPrompt,
        string $userPrompt
    ): AiGeneration {
        if (! config('ai.enabled', true)) {
            throw new RuntimeException('AI Teacher Assistant is currently disabled.', 503);
        }

        if (! $this->provider->isConfigured()) {
            throw new RuntimeException('AI provider is not configured. Set AI_API_KEY in backend environment.', 503);
        }

        $usage = $this->usage($teacher);
        if ($usage['remaining_today'] <= 0) {
            throw new RuntimeException('Daily AI generation limit reached. Please try again tomorrow.', 429);
        }

        try {
            $response = $this->provider->generateJson($systemPrompt, $userPrompt);

            $generation = AiGeneration::create([
                'user_id' => $teacher->id,
                'institution_id' => $teacher->institution_id,
                'feature' => $feature,
                'provider' => $response->provider,
                'model' => $response->model,
                'language' => $language,
                'input_params' => $inputParams,
                'generated_content' => $response->data,
                'status' => AiGeneration::STATUS_DRAFT,
                'prompt_tokens' => $response->promptTokens,
                'completion_tokens' => $response->completionTokens,
            ]);

            Log::info('ai_generation_success', [
                'user_id' => $teacher->id,
                'feature' => $feature,
                'provider' => $response->provider,
                'model' => $response->model,
                'tokens' => $response->promptTokens + $response->completionTokens,
            ]);

            return $generation;
        } catch (\Throwable $e) {
            AiGeneration::create([
                'user_id' => $teacher->id,
                'institution_id' => $teacher->institution_id,
                'feature' => $feature,
                'provider' => $this->provider->name(),
                'model' => $this->provider->model(),
                'language' => $language,
                'input_params' => $inputParams,
                'status' => AiGeneration::STATUS_FAILED,
                'error_message' => $e->getMessage(),
            ]);

            Log::warning('ai_generation_failed', [
                'user_id' => $teacher->id,
                'feature' => $feature,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    private function verifiedCompetencyContext(?int $competencyId): ?array
    {
        if (! $competencyId) {
            return null;
        }
        $comp = Competency::with(['learningDomain.subject:id,name,name_ar', 'learningDomain.level:id,name', 'objectives', 'criteria'])->find($competencyId);
        if (! $comp) {
            return null;
        }

        return [
            'source' => 'verified_institution_curriculum',
            'code' => $comp->code,
            'title' => $comp->title,
            'title_ar' => $comp->title_ar,
            'domain' => $comp->learningDomain?->name,
            'objectives' => $comp->objectives->pluck('title')->all(),
            'criteria' => $comp->criteria->pluck('title')->all(),
        ];
    }
}
