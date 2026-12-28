<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AiGenerationResource;
use App\Http\Resources\LessonPreparationResource;
use App\Models\AiGeneration;
use App\Models\GradeStudent;
use App\Services\AI\AiTeacherAssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class AiTeacherAssistantController extends Controller
{
    public function __construct(private AiTeacherAssistantService $assistant) {}

    private function requireTeacher(Request $request): void
    {
        $user = $request->user();
        abort_unless($user->isTeacher() || $user->isSuperAdmin(), 403, 'Teacher access required.');
    }

    public function usage(Request $request): JsonResponse
    {
        $this->requireTeacher($request);

        return response()->json(['data' => $this->assistant->usage($request->user())]);
    }

    public function history(Request $request)
    {
        $this->requireTeacher($request);

        $items = AiGeneration::where('user_id', $request->user()->id)
            ->where('status', '!=', AiGeneration::STATUS_DISCARDED)
            ->latest()
            ->take(25)
            ->get();

        return AiGenerationResource::collection($items);
    }

    public function lessonPreparation(Request $request): JsonResponse
    {
        $this->requireTeacher($request);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:120'],
            'level' => ['required', 'string', 'max:60'],
            'topic' => ['required', 'string', 'max:255'],
            'learning_unit' => ['nullable', 'string', 'max:255'],
            'duration_minutes' => ['sometimes', 'integer', 'min:15', 'max:180'],
            'competency_id' => ['nullable', 'integer', 'exists:competencies,id'],
            'language' => ['sometimes', 'in:ar,fr,en'],
        ]);

        return $this->respondWithGeneration(fn () => $this->assistant->generateLessonPreparation($request->user(), $validated));
    }

    public function assessment(Request $request): JsonResponse
    {
        $this->requireTeacher($request);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:120'],
            'level' => ['required', 'string', 'max:60'],
            'topic' => ['required', 'string', 'max:255'],
            'assessment_type' => ['required', 'in:quiz,test,exam'],
            'question_types' => ['required', 'array', 'min:1'],
            'question_types.*' => ['in:mcq,short_answer,problem_solving,true_false'],
            'difficulty' => ['sometimes', 'in:easy,medium,hard,mixed'],
            'question_count' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'language' => ['sometimes', 'in:ar,fr,en'],
        ]);

        return $this->respondWithGeneration(fn () => $this->assistant->generateAssessment($request->user(), $validated));
    }

    public function educationalContent(Request $request): JsonResponse
    {
        $this->requireTeacher($request);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:120'],
            'level' => ['required', 'string', 'max:60'],
            'topic' => ['required', 'string', 'max:255'],
            'content_type' => ['required', 'in:revision_exercises,remediation_activities,differentiated_exercises'],
            'target_group' => ['sometimes', 'in:struggling,average,advanced,mixed'],
            'competency_id' => ['nullable', 'integer', 'exists:competencies,id'],
            'language' => ['sometimes', 'in:ar,fr,en'],
        ]);

        return $this->respondWithGeneration(fn () => $this->assistant->generateEducationalContent($request->user(), $validated));
    }

    public function studentAnalysis(Request $request): JsonResponse
    {
        $this->requireTeacher($request);

        $validated = $request->validate([
            'grade_student_id' => ['required', 'uuid', 'exists:grade_students,id'],
            'language' => ['sometimes', 'in:ar,fr,en'],
        ]);

        $student = GradeStudent::with('gradeClass')->findOrFail($validated['grade_student_id']);
        abort_unless((int) $student->gradeClass->user_id === (int) $request->user()->id || $request->user()->isSuperAdmin(), 403, 'You are not authorized to analyze this student.');

        return $this->respondWithGeneration(fn () => $this->assistant->analyzeStudent($request->user(), $student, $validated['language'] ?? 'ar'));
    }

    public function updateDraft(Request $request, AiGeneration $aiGeneration): AiGenerationResource
    {
        abort_unless((int) $aiGeneration->user_id === (int) $request->user()->id, 403);

        $validated = $request->validate([
            'edited_content' => ['required', 'array'],
        ]);

        $aiGeneration->update(['edited_content' => $validated['edited_content']]);

        return new AiGenerationResource($aiGeneration->refresh());
    }

    public function approve(Request $request, AiGeneration $aiGeneration): AiGenerationResource
    {
        abort_unless((int) $aiGeneration->user_id === (int) $request->user()->id, 403);

        $aiGeneration->update([
            'status' => AiGeneration::STATUS_APPROVED,
            'approved_at' => now(),
        ]);

        return new AiGenerationResource($aiGeneration->refresh());
    }

    public function saveAsLessonPrep(Request $request, AiGeneration $aiGeneration): JsonResponse
    {
        abort_unless((int) $aiGeneration->user_id === (int) $request->user()->id, 403);

        $prep = $this->assistant->saveAsLessonPreparation($request->user(), $aiGeneration);

        return (new LessonPreparationResource($prep))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, AiGeneration $aiGeneration): JsonResponse
    {
        abort_unless((int) $aiGeneration->user_id === (int) $request->user()->id, 403);

        $aiGeneration->update(['status' => AiGeneration::STATUS_DISCARDED]);

        return response()->json(['message' => 'AI draft discarded.']);
    }

    private function respondWithGeneration(callable $fn): JsonResponse
    {
        try {
            $gen = $fn();

            return (new AiGenerationResource($gen))->response()->setStatusCode(201);
        } catch (RuntimeException $e) {
            $status = in_array($e->getCode(), [429, 502, 503], true) ? $e->getCode() : 500;

            return response()->json([
                'message' => $e->getMessage(),
                'error_code' => $status === 429 ? 'AI_DAILY_LIMIT_REACHED' : ($status === 503 ? 'AI_PROVIDER_NOT_CONFIGURED' : 'AI_PROVIDER_ERROR'),
            ], $status);
        }
    }
}
