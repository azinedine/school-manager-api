<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Competency\StoreRemediationRequest;
use App\Http\Requests\Competency\UpdateRemediationProgressRequest;
use App\Http\Resources\RemediationActivityResource;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\RemediationActivity;
use App\Services\RemediationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RemediationActivityController extends Controller
{
    public function __construct(private RemediationService $remediations) {}

    public function index(GradeClass $gradeClass)
    {
        $this->authorize('viewForClass', [RemediationActivity::class, $gradeClass]);

        return RemediationActivityResource::collection($this->remediations->listForClass($gradeClass));
    }

    public function store(StoreRemediationRequest $request, GradeClass $gradeClass): JsonResponse
    {
        $activity = $this->remediations->create($request->user(), $gradeClass, $request->validated());

        return (new RemediationActivityResource($activity))->response()->setStatusCode(201);
    }

    public function update(Request $request, RemediationActivity $remediationActivity): RemediationActivityResource
    {
        $this->authorize('update', $remediationActivity);
        $remediationActivity->gradeClass->assertWritable();

        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'activity_date' => ['sometimes', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'string', Rule::in(RemediationActivity::STATUSES)],
        ]);

        $remediationActivity->update($validated);

        return new RemediationActivityResource(
            $remediationActivity->refresh()->load(['competency:id,code,title,title_ar', 'teacher:id,name', 'students.student:id,first_name,last_name,student_number'])
        );
    }

    public function updateStudentProgress(
        UpdateRemediationProgressRequest $request,
        RemediationActivity $remediationActivity,
        GradeStudent $gradeStudent
    ): JsonResponse {
        $entry = $this->remediations->updateStudentProgress(
            $request->user(),
            $remediationActivity,
            $gradeStudent,
            $request->validated()
        );

        return response()->json(['data' => $entry]);
    }
}
