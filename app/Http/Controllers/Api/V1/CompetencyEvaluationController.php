<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Competency\BulkEvaluateCompetencyRequest;
use App\Models\Competency;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\RemediationActivity;
use App\Models\StudentCompetencyEvaluation;
use App\Services\CompetencyAnalyticsService;
use App\Services\CompetencyEvaluationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CompetencyEvaluationController extends Controller
{
    public function __construct(
        private CompetencyEvaluationService $evaluations,
        private CompetencyAnalyticsService $analytics,
    ) {}

    public function index(Request $request, GradeClass $gradeClass): JsonResponse
    {
        $this->authorize('viewForClass', [RemediationActivity::class, $gradeClass]);

        $validated = $request->validate([
            'competency_id' => ['required', 'integer', 'exists:competencies,id'],
            'term' => ['required', 'integer', 'in:1,2,3'],
        ]);

        return response()->json([
            'data' => $this->evaluations->classEvaluations($gradeClass, (int) $validated['competency_id'], (int) $validated['term']),
        ]);
    }

    public function bulkStore(BulkEvaluateCompetencyRequest $request, GradeClass $gradeClass): JsonResponse
    {
        $validated = $request->validated();
        $competency = Competency::findOrFail($validated['competency_id']);
        $this->authorize('view', $competency);

        $saved = $this->evaluations->bulkEvaluate(
            $request->user(),
            $gradeClass,
            $competency,
            (int) $validated['term'],
            $validated['evaluations'],
            $validated['reason'] ?? null
        );

        return response()->json([
            'message' => $saved->count().' competency evaluations saved.',
            'saved_count' => $saved->count(),
        ]);
    }

    public function audits(StudentCompetencyEvaluation $studentCompetencyEvaluation): JsonResponse
    {
        $this->authorize('viewForClass', [RemediationActivity::class, $studentCompetencyEvaluation->gradeClass]);

        $audits = $studentCompetencyEvaluation->audits()->with('editor:id,name')->get()->map(fn ($a) => [
            'id' => $a->id,
            'previous_level' => $a->previous_level,
            'new_level' => $a->new_level,
            'previous_observation' => $a->previous_observation,
            'new_observation' => $a->new_observation,
            'changed_by' => $a->editor?->name,
            'changed_at' => $a->changed_at?->toISOString(),
            'reason' => $a->reason,
        ]);

        return response()->json(['data' => $audits]);
    }

    public function studentProgress(GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorize('viewProfile', $gradeStudent);

        return response()->json([
            'data' => $this->evaluations->studentProgress($gradeStudent),
        ]);
    }

    public function classAnalytics(Request $request, GradeClass $gradeClass): JsonResponse
    {
        $this->authorize('viewForClass', [RemediationActivity::class, $gradeClass]);

        $validated = $request->validate([
            'term' => ['sometimes', 'nullable', 'integer', 'in:1,2,3'],
            'subject_id' => ['sometimes', 'nullable', 'integer', 'exists:subjects,id'],
        ]);

        return response()->json([
            'data' => $this->analytics->classAnalytics(
                $gradeClass,
                isset($validated['term']) ? (int) $validated['term'] : null,
                isset($validated['subject_id']) ? (int) $validated['subject_id'] : null,
            ),
        ]);
    }
}
