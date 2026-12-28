<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Services\GradeManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GradeStudentController extends Controller
{
    /**
     * Get all students for a class with their term grades and server-computed averages.
     */
    public function index(Request $request, GradeClass $gradeClass, GradeManagementService $service): JsonResponse
    {
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $term = (int) $request->query('term', 1);

        return response()->json([
            'data' => $service->classSheet($gradeClass, $term),
            'rules' => $service->ruleForClass($gradeClass),
        ]);
    }

    /**
     * Add a single student to a class.
     */
    public function store(Request $request, GradeClass $gradeClass): JsonResponse
    {
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $gradeClass->assertWritable();

        $validated = $request->validate([
            'student_number' => 'nullable|string|max:50',
            'last_name' => 'required|string|max:100',
            'first_name' => 'required|string|max:100',
            'date_of_birth' => 'nullable|date',
            'special_case' => 'nullable|string|max:50',
        ]);

        $maxOrder = $gradeClass->students()->max('sort_order') ?? 0;

        $student = $gradeClass->students()->create([
            ...$validated,
            'sort_order' => $maxOrder + 1,
        ]);

        return response()->json([
            'data' => $student,
            'message' => 'Student added successfully',
        ], 201);
    }

    /**
     * Batch add students to a class (for Excel import).
     */
    public function batchStore(Request $request, GradeClass $gradeClass): JsonResponse
    {
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $gradeClass->assertWritable();

        $validated = $request->validate([
            'students' => 'required|array|min:1',
            'students.*.student_number' => 'nullable|string|max:50',
            'students.*.last_name' => 'required|string|max:100',
            'students.*.first_name' => 'required|string|max:100',
            'students.*.date_of_birth' => 'nullable|date',
            'students.*.special_case' => 'nullable|string|max:50',
        ]);

        $maxOrder = $gradeClass->students()->max('sort_order') ?? 0;
        $created = [];

        DB::transaction(function () use ($gradeClass, $validated, &$maxOrder, &$created) {
            foreach ($validated['students'] as $studentData) {
                $maxOrder++;
                $created[] = $gradeClass->students()->create([
                    ...$studentData,
                    'sort_order' => $maxOrder,
                ]);
            }
        });

        return response()->json([
            'data' => $created,
            'message' => count($created).' students added successfully',
        ], 201);
    }

    /**
     * Update a student.
     */
    public function update(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $gradeClass = $gradeStudent->gradeClass;
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $gradeClass->assertWritable();

        $validated = $request->validate([
            'student_number' => 'nullable|string|max:50',
            'last_name' => 'sometimes|string|max:100',
            'first_name' => 'sometimes|string|max:100',
            'date_of_birth' => 'nullable|date',
            'special_case' => 'nullable|string|max:50',
        ]);

        $gradeStudent->update($validated);

        return response()->json([
            'data' => $gradeStudent,
            'message' => 'Student updated successfully',
        ]);
    }

    /**
     * Delete a student.
     */
    public function destroy(GradeStudent $gradeStudent): JsonResponse
    {
        $gradeClass = $gradeStudent->gradeClass;
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $gradeClass->assertWritable();

        $gradeStudent->delete();

        return response()->json([
            'message' => 'Student removed successfully',
        ]);
    }

    /**
     * Move a student to a different class.
     */
    public function move(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $gradeClass = $gradeStudent->gradeClass;
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $gradeClass->assertWritable();

        $validated = $request->validate([
            'grade_class_id' => 'required|uuid|exists:grade_classes,id',
        ]);

        // Verify target class belongs to same teacher
        $targetClass = GradeClass::find($validated['grade_class_id']);
        if ($targetClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Target class not found'], 404);
        }
        $targetClass->assertWritable();

        $fromClassId = $gradeStudent->grade_class_id;
        $maxOrder = $targetClass->students()->max('sort_order') ?? 0;
        \App\Models\StudentTransfer::create([
            'grade_student_id' => $gradeStudent->id,
            'from_class_id' => $fromClassId,
            'to_class_id' => $targetClass->id,
            'performed_by' => Auth::id(),
        ]);
        $gradeStudent->update([
            'grade_class_id' => $validated['grade_class_id'],
            'sort_order' => $maxOrder + 1,
        ]);

        return response()->json([
            'data' => $gradeStudent->fresh(),
            'message' => 'Student moved successfully',
        ]);
    }

    /**
     * Reorder students in a class.
     */
    public function reorder(Request $request, GradeClass $gradeClass): JsonResponse
    {
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        $gradeClass->assertWritable();

        $validated = $request->validate([
            'order' => 'required|array',
            'order.*' => ['uuid', Rule::exists('grade_students', 'id')->where('grade_class_id', $gradeClass->id)],
        ]);

        DB::transaction(function () use ($validated) {
            foreach ($validated['order'] as $index => $studentId) {
                GradeStudent::where('id', $studentId)->update(['sort_order' => $index + 1]);
            }
        });

        return response()->json([
            'message' => 'Students reordered successfully',
        ]);
    }
}
