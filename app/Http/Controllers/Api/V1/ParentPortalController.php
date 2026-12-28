<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GradeStudent;
use App\Policies\ParentChildPolicy;
use App\Services\ParentPortalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ParentPortalController extends Controller
{
    public function __construct(private ParentPortalService $portal) {}

    private function authorizeChild(Request $request, GradeStudent $gradeStudent): void
    {
        $user = $request->user();
        abort_unless((new ParentChildPolicy)->accessChild($user, $gradeStudent), 403, 'You are not authorized to access this student.');
    }

    private function requireParent(Request $request): void
    {
        abort_unless($request->user()->isParent(), 403, 'Parent access required.');
    }

    public function children(Request $request): JsonResponse
    {
        $this->requireParent($request);

        return response()->json(['data' => $this->portal->children($request->user())]);
    }

    public function overview(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorizeChild($request, $gradeStudent);

        return response()->json(['data' => $this->portal->childOverview($request->user(), $gradeStudent)]);
    }

    public function academics(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorizeChild($request, $gradeStudent);

        return response()->json(['data' => $this->portal->childAcademics($gradeStudent)]);
    }

    public function attendance(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorizeChild($request, $gradeStudent);

        return response()->json(['data' => $this->portal->childAttendance($request->user(), $gradeStudent)]);
    }

    public function behavior(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorizeChild($request, $gradeStudent);

        return response()->json(['data' => $this->portal->childBehavior($gradeStudent)]);
    }

    public function report(Request $request, GradeStudent $gradeStudent): JsonResponse
    {
        $this->authorizeChild($request, $gradeStudent);

        return response()->json(['data' => $this->portal->childReport($request->user(), $gradeStudent)]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $this->requireParent($request);

        return response()->json(['data' => $this->portal->notifications($request->user())]);
    }

    public function announcements(Request $request): JsonResponse
    {
        $this->requireParent($request);

        return response()->json(['data' => $this->portal->announcements($request->user())]);
    }

    public function messages(Request $request): JsonResponse
    {
        $this->requireParent($request);

        return response()->json(['data' => $this->portal->messages($request->user())]);
    }

    public function sendMessage(Request $request): JsonResponse
    {
        $this->requireParent($request);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:2000'],
            'grade_student_id' => ['nullable', 'uuid', 'exists:grade_students,id'],
            'recipient_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $msg = $this->portal->sendMessage($request->user(), $validated);

        return response()->json(['data' => $msg], 201);
    }
}
