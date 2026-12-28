<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Competency\StoreLearningDomainRequest;
use App\Http\Requests\Competency\UpdateLearningDomainRequest;
use App\Http\Resources\LearningDomainResource;
use App\Models\LearningDomain;
use App\Services\CompetencyFrameworkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LearningDomainController extends Controller
{
    public function __construct(private CompetencyFrameworkService $framework) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', LearningDomain::class);

        $filters = $request->validate([
            'institution_id' => ['sometimes', 'integer'],
            'subject_id' => ['sometimes', 'integer'],
            'level_id' => ['sometimes', 'integer'],
            'include_inactive' => ['sometimes', 'boolean'],
        ]);

        return LearningDomainResource::collection($this->framework->listDomains($request->user(), $filters));
    }

    public function store(StoreLearningDomainRequest $request): JsonResponse
    {
        $domain = $this->framework->createDomain($request->user(), $request->validated());

        return (new LearningDomainResource($domain))->response()->setStatusCode(201);
    }

    public function update(UpdateLearningDomainRequest $request, LearningDomain $learningDomain): LearningDomainResource
    {
        return new LearningDomainResource($this->framework->updateDomain($learningDomain, $request->validated()));
    }

    public function destroy(LearningDomain $learningDomain): JsonResponse
    {
        $this->authorize('delete', $learningDomain);

        $learningDomain->delete();

        return response()->json(['message' => 'Learning domain deleted.']);
    }
}
