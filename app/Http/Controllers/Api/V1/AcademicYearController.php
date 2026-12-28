<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AcademicYear\ExecuteTransitionRequest;
use App\Http\Requests\AcademicYear\StoreAcademicYearRequest;
use App\Http\Requests\AcademicYear\TransitionPreviewRequest;
use App\Http\Requests\AcademicYear\UpdateAcademicYearRequest;
use App\Http\Resources\AcademicYearResource;
use App\Http\Resources\AcademicYearTransitionResource;
use App\Models\AcademicYear;
use App\Services\AcademicYearService;
use App\Services\AcademicYearTransitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AcademicYearController extends Controller
{
    public function __construct(
        private AcademicYearService $years,
        private AcademicYearTransitionService $transitions,
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', AcademicYear::class);

        $filters = $request->validate([
            'institution_id' => ['sometimes', 'integer'],
            'status' => ['sometimes', 'in:'.implode(',', AcademicYear::STATUSES)],
            'with_archived' => ['sometimes', 'boolean'],
        ]);

        return AcademicYearResource::collection($this->years->list($request->user(), $filters));
    }

    /** The active academic year of the caller's institution (null data when none). */
    public function current(Request $request): JsonResponse
    {
        $this->authorize('viewAny', AcademicYear::class);

        $year = $this->years->activeFor($request->user()->institution_id);

        return response()->json([
            'data' => $year ? new AcademicYearResource($year) : null,
        ]);
    }

    public function store(StoreAcademicYearRequest $request): JsonResponse
    {
        $year = $this->years->create($request->user(), $request->validated());

        return (new AcademicYearResource($year))->response()->setStatusCode(201);
    }

    public function show(AcademicYear $academicYear): AcademicYearResource
    {
        $this->authorize('view', $academicYear);

        return new AcademicYearResource($academicYear->loadCount('gradeClasses'));
    }

    public function update(UpdateAcademicYearRequest $request, AcademicYear $academicYear): AcademicYearResource
    {
        return new AcademicYearResource($this->years->update($academicYear, $request->validated()));
    }

    public function destroy(AcademicYear $academicYear): JsonResponse
    {
        $this->authorize('delete', $academicYear);

        $this->years->delete($academicYear);

        return response()->json(['message' => 'Academic year deleted successfully.']);
    }

    public function activate(AcademicYear $academicYear): AcademicYearResource
    {
        $this->authorize('activate', $academicYear);

        $activated = $this->years->activate($academicYear);
        app(\App\Services\NotificationDispatcherService::class)->notifyAcademicYearActivated($activated);

        return new AcademicYearResource($activated);
    }

    public function close(AcademicYear $academicYear): AcademicYearResource
    {
        $this->authorize('close', $academicYear);

        return new AcademicYearResource($this->years->close($academicYear));
    }

    public function archive(AcademicYear $academicYear): AcademicYearResource
    {
        $this->authorize('archive', $academicYear);

        return new AcademicYearResource($this->years->archive($academicYear));
    }

    public function unarchive(AcademicYear $academicYear): AcademicYearResource
    {
        $this->authorize('archive', $academicYear);

        return new AcademicYearResource($this->years->unarchive($academicYear));
    }

    public function transitionPreview(TransitionPreviewRequest $request, AcademicYear $academicYear): JsonResponse
    {
        $to = AcademicYear::findOrFail($request->validated('to_year_id'));
        $this->authorize('transition', $to);

        return response()->json([
            'data' => $this->transitions->preview($request->user(), $academicYear, $to),
        ]);
    }

    public function transition(ExecuteTransitionRequest $request, AcademicYear $academicYear): JsonResponse
    {
        $payload = $request->validated();
        $to = AcademicYear::findOrFail($payload['to_year_id']);
        $this->authorize('transition', $to);

        $transition = $this->transitions->execute($request->user(), $academicYear, $to, $payload);

        return (new AcademicYearTransitionResource($transition))->response()->setStatusCode(201);
    }
}
