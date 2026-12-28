<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GradeAudit;
use App\Models\GradeStudent;
use App\Services\GradeManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class StudentGradeController extends Controller
{
    public function __construct(private GradeManagementService $gradeService) {}

    /**
     * Update grades for a student for a specific term (with audit trail).
     */
    public function update(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $gradeClass = $gradeStudent->gradeClass;
        $user = $request->user();

        if ($gradeClass->user_id !== Auth::id() && ! $user->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $gradeClass->assertWritable();

        $validated = $request->validate([
            'term' => 'required|integer|in:1,2,3',
            'behavior' => 'sometimes|numeric|min:0|max:5',
            'applications' => 'sometimes|numeric|min:0|max:5',
            'notebook' => 'sometimes|numeric|min:0|max:5',
            'assignment' => 'sometimes|numeric|min:0|max:20',
            'exam' => 'sometimes|numeric|min:0|max:20',
            'reason' => 'nullable|string|max:255',
        ]);

        $term = (int) $validated['term'];
        $reason = $validated['reason'] ?? null;
        unset($validated['term'], $validated['reason']);

        $grade = $this->gradeService->updateStudentGrade($user, $gradeStudent, $term, $validated, $reason);

        if (\App\Services\GradeCalculator::hasResults($grade->assignment, $grade->exam)) {
            $ca = \App\Services\GradeCalculator::continuousAssessment((float) $grade->behavior, (float) $grade->applications, (float) $grade->notebook, 0, 0);
            $avg = \App\Services\GradeCalculator::finalAverage($ca, (float) $grade->assignment, (float) $grade->exam);
            app(\App\Services\NotificationDispatcherService::class)->notifyGradesUpdated($gradeStudent, $avg);
        }

        return response()->json([
            'data' => $grade,
            'message' => 'Grades updated successfully',
        ]);
    }

    /**
     * Batch update grades for multiple students (with audit trail).
     */
    public function batchUpdate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'term' => 'required|integer|in:1,2,3',
            'reason' => 'nullable|string|max:255',
            'grades' => 'required|array|min:1',
            'grades.*.student_id' => 'required|uuid|exists:grade_students,id',
            'grades.*.behavior' => 'sometimes|numeric|min:0|max:5',
            'grades.*.applications' => 'sometimes|numeric|min:0|max:5',
            'grades.*.notebook' => 'sometimes|numeric|min:0|max:5',
            'grades.*.assignment' => 'sometimes|numeric|min:0|max:20',
            'grades.*.exam' => 'sometimes|numeric|min:0|max:20',
        ]);

        $term = (int) $validated['term'];
        $reason = $validated['reason'] ?? null;
        $user = $request->user();
        $userId = Auth::id();
        $updated = 0;

        DB::transaction(function () use ($validated, $term, $reason, $user, $userId, &$updated) {
            foreach ($validated['grades'] as $gradeData) {
                $student = GradeStudent::with('gradeClass')->find($gradeData['student_id']);

                if (! $student || $student->gradeClass->user_id !== $userId) {
                    continue;
                }

                $student->gradeClass->assertWritable();

                $gradeFields = collect($gradeData)->except('student_id')->toArray();
                $this->gradeService->updateStudentGrade($user, $student, $term, $gradeFields, $reason);

                $updated++;
            }
        });

        return response()->json([
            'message' => "$updated grades updated successfully",
            'updated' => $updated,
        ]);
    }

    /**
     * Get the grade modification audit log for a student.
     */
    public function audits(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorize('viewProfile', $gradeStudent);

        $term = $request->query('term');

        $audits = GradeAudit::with('editor:id,name')
            ->where('grade_student_id', $gradeStudent->id)
            ->when($term, fn ($q) => $q->where('term', (int) $term))
            ->orderByDesc('changed_at')
            ->orderByDesc('id')
            ->take(100)
            ->get()
            ->map(fn (GradeAudit $a) => [
                'id' => $a->id,
                'term' => $a->term,
                'field' => $a->field,
                'previous_value' => $a->previous_value,
                'new_value' => $a->new_value,
                'changed_by' => $a->editor?->name,
                'changed_at' => $a->changed_at?->toISOString(),
                'reason' => $a->reason,
            ]);

        return response()->json(['data' => $audits]);
    }
}
