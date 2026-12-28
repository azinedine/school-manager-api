<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\GradeStudent;
use App\Models\ParentStudentLink;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin-only management of parent-student links and institution announcements.
 */
class ParentLinkController extends Controller
{
    private function requireAdmin(User $user): void
    {
        abort_unless($user->isSuperAdmin() || $user->isAdmin() || $user->isManager(), 403, 'Administrator access required.');
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        $this->requireAdmin($actor);

        $validated = $request->validate([
            'parent_id' => ['required', 'integer', 'exists:users,id'],
            'grade_student_id' => ['required', 'uuid', 'exists:grade_students,id'],
            'relationship' => ['sometimes', 'string', Rule::in(ParentStudentLink::RELATIONSHIPS)],
        ]);

        $parent = User::findOrFail($validated['parent_id']);
        abort_unless($parent->isParent(), 422, 'Target user must have the parent role.');

        $student = GradeStudent::with('gradeClass.teacher')->findOrFail($validated['grade_student_id']);
        if (! $actor->isSuperAdmin()) {
            abort_if($actor->institution_id === null || (int) $student->gradeClass->teacher?->institution_id !== (int) $actor->institution_id, 403);
        }

        $link = ParentStudentLink::updateOrCreate(
            ['parent_id' => $parent->id, 'grade_student_id' => $student->id],
            ['relationship' => $validated['relationship'] ?? 'guardian', 'linked_by' => $actor->id]
        );

        return response()->json(['data' => $link], 201);
    }

    public function destroy(Request $request, ParentStudentLink $parentStudentLink): JsonResponse
    {
        $actor = $request->user();
        $this->requireAdmin($actor);

        if (! $actor->isSuperAdmin()) {
            $instId = $parentStudentLink->student?->gradeClass?->teacher?->institution_id;
            abort_if($actor->institution_id === null || (int) $instId !== (int) $actor->institution_id, 403);
        }

        $parentStudentLink->delete();

        return response()->json(['message' => 'Parent link removed.']);
    }

    public function storeAnnouncement(Request $request): JsonResponse
    {
        $actor = $request->user();
        $this->requireAdmin($actor);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:4000'],
            'audience' => ['sometimes', 'in:all,parents,teachers'],
            'institution_id' => [$actor->isSuperAdmin() ? 'required' : 'prohibited', 'integer', 'exists:institutions,id'],
        ]);

        $instId = $actor->isSuperAdmin() ? (int) $validated['institution_id'] : $actor->institution_id;
        abort_if($instId === null, 403);

        $announcement = Announcement::create([
            'institution_id' => $instId,
            'author_id' => $actor->id,
            'title' => $validated['title'],
            'body' => $validated['body'],
            'audience' => $validated['audience'] ?? 'parents',
            'published_at' => now(),
        ]);

        app(\App\Services\NotificationDispatcherService::class)->notifyAnnouncement($announcement);

        return response()->json(['data' => $announcement], 201);
    }
}
