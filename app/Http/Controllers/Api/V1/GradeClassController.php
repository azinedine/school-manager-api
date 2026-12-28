<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GradeClass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Exceptions\AcademicYearException;
use App\Models\AcademicYear;
use App\Services\AcademicYearService;
use App\Services\GradeManagementService;

class GradeClassController extends Controller
{
    public function __construct(private AcademicYearService $academicYears) {}

    /**
     * Get all classes for the authenticated teacher.
     */
    public function index(Request $request): JsonResponse
    {
        $year = $request->query('year');

        $query = GradeClass::forTeacher(Auth::id())
            ->with(['students' => function ($q) {
                $q->orderBy('sort_order');
            }]);

        if ($request->filled('academic_year_id')) {
            $query->where('academic_year_id', (int) $request->query('academic_year_id'));
        } elseif ($year) {
            // Legacy filter by name: accept both "2026-2027" and "2026/2027"
            $normalized = AcademicYear::normalizeName((string) $year);
            $query->when($normalized,
                fn ($q) => $q->whereIn('academic_year', [$normalized, str_replace('/', '-', $normalized)]),
                fn ($q) => $q->forYear($year));
        }

        $classes = $query->orderBy('name')->get();

        return response()->json([
            'data' => $classes,
        ]);
    }

    /**
     * Create a new class.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'subject' => 'nullable|string|max:100',
            'grade_level' => 'nullable|string|max:100',
            'coefficient' => 'sometimes|numeric|min:0.5|max:10',
            'academic_year' => 'nullable|string|max:20',
            'academic_year_id' => 'nullable|integer|exists:academic_years,id',
        ]);

        // Attach the class to its academic year (explicit id > legacy name > institution's active year).
        $year = $this->academicYears->resolveForClass(
            $request->user(),
            $validated['academic_year_id'] ?? null,
            $validated['academic_year'] ?? null
        );

        unset($validated['academic_year_id']);
        if ($year) {
            $validated['academic_year'] = $year->name;
            $validated['academic_year_id'] = $year->id;
        } elseif (empty($validated['academic_year'])) {
            throw new AcademicYearException(
                'No active academic year is configured for your institution.',
                'NO_ACTIVE_ACADEMIC_YEAR'
            );
        }

        $gradeClass = GradeClass::create([
            'user_id' => Auth::id(),
            ...$validated,
        ]);

        return response()->json([
            'data' => $gradeClass,
            'message' => 'Class created successfully',
        ], 201);
    }

    /**
     * Get a specific class with students.
     */
    public function show(GradeClass $gradeClass): JsonResponse
    {
        // Authorization check
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $gradeClass->load(['students.grades']);

        return response()->json([
            'data' => $gradeClass,
        ]);
    }

    /**
     * Update a class.
     */
    public function update(Request $request, GradeClass $gradeClass): JsonResponse
    {
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $gradeClass->assertWritable();

        $validated = $request->validate([
            'name' => 'sometimes|string|max:100',
            'subject' => 'nullable|string|max:100',
            'grade_level' => 'nullable|string|max:100',
            'coefficient' => 'sometimes|numeric|min:0.5|max:10',
        ]);

        $gradeClass->update($validated);

        return response()->json([
            'data' => $gradeClass,
            'message' => 'Class updated successfully',
        ]);
    }

    /**
     * Delete a class and all its students.
     */
    public function destroy(GradeClass $gradeClass): JsonResponse
    {
        if ($gradeClass->user_id !== Auth::id()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $gradeClass->assertWritable();

        $gradeClass->delete();

        return response()->json([
            'message' => 'Class deleted successfully',
        ]);
    }

    /**
     * Delete all classes for the authenticated teacher.
     */
    public function destroyAll(): JsonResponse
    {
        // Never wipe historical data: classes of closed/archived academic years are preserved.
        $deletable = fn () => GradeClass::forTeacher(Auth::id())
            ->where(fn ($q) => $q->whereNull('academic_year_id')
                ->orWhereHas('academicYear', fn ($y) => $y->whereIn('status', [AcademicYear::STATUS_DRAFT, AcademicYear::STATUS_ACTIVE])));

        $count = $deletable()->count();

        $deletable()->delete();

        return response()->json([
            'message' => 'All classes deleted successfully',
            'deleted_count' => $count,
        ]);
    }

    /**
     * Class performance report (trimester comparisons, ranking if permitted, subject/annual averages).
     */
    public function report(Request $request, GradeClass $gradeClass, GradeManagementService $service): JsonResponse
    {
        $user = $request->user();
        $isOwner = (int) $gradeClass->user_id === (int) $user->id;
        $isInstAdmin = ($user->isAdmin() || $user->isManager())
            && $user->institution_id !== null
            && (int) $gradeClass->teacher?->institution_id === (int) $user->institution_id;

        if (! $isOwner && ! $isInstAdmin && ! $user->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        return response()->json(['data' => $service->classReport($gradeClass)]);
    }
}
