<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TeacherResource;
use App\Models\User;
use App\Repositories\Contracts\TeacherRepositoryInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TeacherController extends Controller
{
    protected $teacherRepository;

    /**
     * Constructor injection.
     */
    public function __construct(TeacherRepositoryInterface $teacherRepository)
    {
        $this->teacherRepository = $teacherRepository;
    }

    /**
     * Display a listing of teachers.
     */
    public function index(Request $request)
    {
        Gate::authorize('viewAny', User::class);

        $user = $request->user();
        if (! $user->isSuperAdmin()) {
            abort_if($user->institution_id === null, 403);
            $teachers = User::where('role', 'teacher')
                ->where('institution_id', $user->institution_id)
                ->with(['institution', 'wilaya', 'municipality'])
                ->latest()
                ->paginate(20);

            return TeacherResource::collection($teachers);
        }

        $teachers = $this->teacherRepository->getAllTeachers();

        return TeacherResource::collection($teachers);
    }

    /**
     * Remove the specified teacher from storage.
     */
    public function destroy($id)
    {
        $teacher = User::where('role', 'teacher')->findOrFail($id);
        Gate::authorize('delete', $teacher);
        $teacher->delete();

        return response()->json([
            'message' => 'Teacher account deleted successfully',
        ]);
    }
}
