<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Competency\StoreCompetencyRequest;
use App\Http\Requests\Competency\UpdateCompetencyRequest;
use App\Http\Resources\CompetencyResource;
use App\Models\Competency;
use App\Models\CompetencyCriterion;
use App\Models\CompetencyObjective;
use App\Services\CompetencyFrameworkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CompetencyController extends Controller
{
    public function __construct(private CompetencyFrameworkService $framework) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Competency::class);

        $filters = $request->validate([
            'learning_domain_id' => ['sometimes', 'integer'],
            'subject_id' => ['sometimes', 'integer'],
            'level_id' => ['sometimes', 'integer'],
            'include_inactive' => ['sometimes', 'boolean'],
        ]);

        return CompetencyResource::collection($this->framework->listCompetencies($request->user(), $filters));
    }

    public function store(StoreCompetencyRequest $request): JsonResponse
    {
        $comp = $this->framework->createCompetency($request->validated());

        return (new CompetencyResource($comp))->response()->setStatusCode(201);
    }

    public function show(Competency $competency): CompetencyResource
    {
        $this->authorize('view', $competency);

        return new CompetencyResource($competency->load(['learningDomain.subject:id,name,name_ar', 'learningDomain.level:id,name,name_ar', 'objectives', 'criteria']));
    }

    public function update(UpdateCompetencyRequest $request, Competency $competency): CompetencyResource
    {
        return new CompetencyResource($this->framework->updateCompetency($competency, $request->validated()));
    }

    public function destroy(Competency $competency): JsonResponse
    {
        $this->authorize('delete', $competency);

        $competency->delete();

        return response()->json(['message' => 'Competency deleted.']);
    }

    public function storeObjective(Request $request, Competency $competency): JsonResponse
    {
        $this->authorize('update', $competency);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'title_ar' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        return response()->json(['data' => $this->framework->addObjective($competency, $data)], 201);
    }

    public function destroyObjective(CompetencyObjective $competencyObjective): JsonResponse
    {
        $this->authorize('update', $competencyObjective->competency);

        $competencyObjective->delete();

        return response()->json(['message' => 'Objective deleted.']);
    }

    public function storeCriterion(Request $request, Competency $competency): JsonResponse
    {
        $this->authorize('update', $competency);

        $data = $request->validate([
            'competency_objective_id' => ['nullable', 'integer', 'exists:competency_objectives,id'],
            'title' => ['required', 'string', 'max:255'],
            'title_ar' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        return response()->json(['data' => $this->framework->addCriterion($competency, $data)], 201);
    }

    public function destroyCriterion(CompetencyCriterion $competencyCriterion): JsonResponse
    {
        $this->authorize('update', $competencyCriterion->competency);

        $competencyCriterion->delete();

        return response()->json(['message' => 'Criterion deleted.']);
    }
}
