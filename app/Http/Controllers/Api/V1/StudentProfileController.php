<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StudentProfile\StudentDirectoryRequest;
use App\Http\Resources\StudentSummaryResource;
use App\Models\GradeStudent;
use App\Services\StudentProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentProfileController extends Controller
{
    public function __construct(private StudentProfileService $profiles) {}

    /** Student directory, scoped by role (teacher: own classes, admin/manager: institution). */
    public function index(StudentDirectoryRequest $request)
    {
        // Students, parents and role-less accounts have no directory.
        abort_unless($request->user()->isTeacher() || $request->user()->isAdmin()
            || $request->user()->isManager() || $request->user()->isSuperAdmin(), 403);

        return StudentSummaryResource::collection($this->profiles->directory($request->user(), $request->validated()));
    }

    public function show(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorize('viewProfile', $gradeStudent);

        return response()->json(['data' => $this->profiles->overview($request->user(), $gradeStudent)]);
    }

    public function academics(GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorize('viewProfile', $gradeStudent);

        return response()->json(['data' => $this->profiles->academics($gradeStudent)]);
    }

    public function attendance(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorize('viewProfile', $gradeStudent);

        return response()->json(['data' => $this->profiles->attendance($request->user(), $gradeStudent)]);
    }

    public function behavior(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorize('viewProfile', $gradeStudent);

        return response()->json(['data' => $this->profiles->behavior($request->user(), $gradeStudent)]);
    }

    public function documents(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorize('viewProfile', $gradeStudent);

        return response()->json(['data' => $this->profiles->documents($request->user(), $gradeStudent)]);
    }

    public function timeline(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorize('viewProfile', $gradeStudent);

        return response()->json(['data' => $this->profiles->timeline($request->user(), $gradeStudent)]);
    }
}
