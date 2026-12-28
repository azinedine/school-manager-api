<?php

namespace App\Http\Controllers;

use App\Http\Resources\StudentReportResource;
use App\Models\GradeStudent;
use App\Models\StudentReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class StudentReportController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', StudentReport::class);

        $query = StudentReport::with(['student', 'teacher', 'institution']);
        $user = $request->user();

        if ($user->isSuperAdmin()) {
            // unrestricted
        } elseif ($user->isAdmin() || $user->isManager()) {
            abort_if($user->institution_id === null, 403);
            $query->where('institution_id', $user->institution_id);
        } else {
            $query->where('teacher_id', $user->id);
        }

        if ($request->has('student_id')) {
            $query->where('student_id', $request->student_id);
        }

        if ($request->has('class_id')) {
            $query->whereHas('student', function ($q) use ($request) {
                $q->where('grade_class_id', $request->class_id);
            });
        }

        return StudentReportResource::collection($query->latest()->paginate(15));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:grade_students,id',
            'incident_description' => 'required|string',
            'sanctions' => 'nullable|array',
            'report_date' => 'required|date',
            'other_sanction' => 'nullable|string',
        ]);

        // Auto-resolve relationships
        $student = GradeStudent::with(['gradeClass.academicYear', 'gradeClass.teacher'])->findOrFail($validated['student_id']);
        $teacher = $request->user();

        Gate::authorize('createForStudent', [StudentReport::class, $student]);

        $institutionId = $student->gradeClass->teacher?->institution_id ?? $teacher->institution_id;
        abort_if($institutionId === null, 422, 'Institution is required to file a student report.');

        $reportNumber = $this->generateReportNumber($institutionId);

        $report = StudentReport::create([
            'institution_id' => $institutionId,
            'teacher_id' => $teacher->id,
            'student_id' => $student->id,
            'report_number' => $reportNumber,
            'academic_year' => $student->gradeClass->academicYear?->name ?? $student->gradeClass->academic_year,
            'report_date' => $validated['report_date'],
            'incident_description' => $validated['incident_description'],
            'sanctions' => $validated['sanctions'] ?? [],
            'other_sanction' => $validated['other_sanction'] ?? null,
            'status' => 'finalized',
            'meta' => [
                'class_name' => $student->gradeClass->name ?? 'Unknown',
                'student_name' => "{$student->first_name} {$student->last_name}",
            ],
        ]);

        return new StudentReportResource($report);
    }

    public function show(StudentReport $studentReport)
    {
        Gate::authorize('view', $studentReport);

        return new StudentReportResource($studentReport->load(['student', 'teacher']));
    }

    public function update(Request $request, StudentReport $studentReport)
    {
        Gate::authorize('update', $studentReport);

        $validated = $request->validate([
            'incident_description' => 'string',
            'sanctions' => 'nullable|array',
            'other_sanction' => 'nullable|string',
        ]);

        $studentReport->update($validated);

        return new StudentReportResource($studentReport);
    }

    public function destroy(StudentReport $studentReport)
    {
        Gate::authorize('delete', $studentReport);

        $studentReport->delete();

        return response()->noContent();
    }

    private function generateReportNumber($institutionId)
    {
        // Simple generation logic, can be improved
        $count = StudentReport::where('institution_id', $institutionId)->count();

        return sprintf('R-%04d', $count + 1);
    }
}
