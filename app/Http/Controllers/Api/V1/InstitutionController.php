<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Institution\GetInstitutionsRequest;
use App\Http\Requests\Institution\StoreInstitutionRequest;
use App\Http\Requests\Institution\UpdateInstitutionRequest;
use App\Http\Resources\InstitutionResource;
use App\Models\Institution;
use App\Models\InstitutionAudit;
use App\Models\InstitutionImportLog;
use App\Models\Municipality;
use App\Models\Wilaya;
use App\Services\InstitutionImportService;
use App\Services\InstitutionService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class InstitutionController extends Controller
{
    use ApiResponse;

    public function __construct(
        private InstitutionService $institutionService
    ) {}

    /**
     * Display a listing of institutions.
     *
     * GET /api/v1/institutions
     *
     * Query params:
     *   - wilaya_id: Filter by wilaya
     *   - municipality_id: Filter by municipality
     *   - type: Filter by institution type
     *   - search: Search by name/address
     *   - is_active: Filter by active status
     *   - per_page: Items per page (default: 15)
     */
    public function index(GetInstitutionsRequest $request): JsonResponse
    {
        // Gate::authorize('viewAny', Institution::class); // Permissions handled by route/public access

        $filters = $request->only([
            'wilaya_id',
            'municipality_id',
            'type',
            'search',
            'is_active',
            'is_verified',
            'with_trashed',
        ]);

        $perPage = min($request->input('per_page', 15), 100);
        $institutions = $this->institutionService->list($filters, $perPage);

        return $this->successWithPagination(
            InstitutionResource::collection($institutions)->resource,
            'Institutions retrieved successfully'
        );
    }

    /**
     * Store a newly created institution.
     *
     * POST /api/v1/institutions
     */
    public function store(StoreInstitutionRequest $request): JsonResponse
    {
        $institution = $this->institutionService->create($request->validated());

        InstitutionAudit::create([
            'institution_id' => $institution->id,
            'user_id' => $request->user()?->id,
            'action' => 'created',
            'changes' => $request->validated(),
        ]);

        return $this->created(
            new InstitutionResource($institution),
            'Institution created successfully'
        );
    }

    /**
     * Display the specified institution.
     *
     * GET /api/v1/institutions/{institution}
     */
    public function show(Institution $institution): JsonResponse
    {
        // Gate::authorize('view', $institution); // Permissions handled by route/public access

        $institution->load(['wilaya', 'municipality']);

        return $this->success(
            new InstitutionResource($institution),
            'Institution retrieved successfully'
        );
    }

    /**
     * Update the specified institution.
     *
     * PUT /api/v1/institutions/{institution}
     */
    public function update(UpdateInstitutionRequest $request, Institution $institution): JsonResponse
    {
        $before = $institution->only(['name', 'name_ar', 'type', 'wilaya_id', 'municipality_id', 'is_active', 'is_verified', 'verification_status']);
        $institution = $this->institutionService->update($institution, $request->validated());

        InstitutionAudit::create([
            'institution_id' => $institution->id,
            'user_id' => $request->user()?->id,
            'action' => 'updated',
            'changes' => ['before' => $before, 'after' => $request->validated()],
        ]);

        return $this->success(
            new InstitutionResource($institution),
            'Institution updated successfully'
        );
    }

    /**
     * Remove the specified institution (soft delete).
     *
     * DELETE /api/v1/institutions/{institution}
     */
    public function destroy(Institution $institution): JsonResponse
    {
        Gate::authorize('delete', $institution);

        $this->institutionService->delete($institution);

        return $this->success(null, 'Institution deleted successfully');
    }

    /**
     * Restore a soft-deleted institution.
     *
     * POST /api/v1/institutions/{id}/restore
     */
    public function restore(int $id): JsonResponse
    {
        $institution = Institution::withTrashed()->findOrFail($id);
        Gate::authorize('restore', $institution);

        $this->institutionService->restore($id);

        return $this->success(null, 'Institution restored successfully');
    }

    /**
     * Get active institutions belonging to a specific commune (municipality).
     *
     * GET /api/communes/{municipality}/institutions
     * GET /api/v1/communes/{municipality}/institutions
     */
    public function getByCommune(Municipality $municipality, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['sometimes', 'string', Rule::in(['middle', 'secondary', 'primary', 'university', 'vocational', 'other'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $filters = [
            'wilaya_id' => $municipality->wilaya_id,
            'municipality_id' => $municipality->id,
            'is_active' => true,
        ];

        if (! empty($validated['search'])) {
            $filters['search'] = trim((string) $validated['search']);
        }

        if (! empty($validated['type'])) {
            $filters['type'] = $validated['type'];
        }

        if (isset($validated['per_page']) || isset($validated['page'])) {
            $perPage = (int) ($validated['per_page'] ?? 50);
            $paginator = $this->institutionService->list($filters, $perPage);

            return $this->successWithPagination(
                InstitutionResource::collection($paginator)->resource,
                'Institutions retrieved successfully'
            );
        }

        $institutions = $this->institutionService->all($filters);

        return $this->success(
            InstitutionResource::collection($institutions),
            'Institutions retrieved successfully'
        );
    }

    /**
     * Admin-only data quality summary for imported and manual institutions.
     *
     * GET /api/v1/institutions/data-quality
     */
    public function dataQuality(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin() || $request->user()?->isAdmin(), 403);

        $total = Institution::count();
        $middleCount = Institution::where('type', 'middle')->count();
        $secondaryCount = Institution::where('type', 'secondary')->count();
        $unverifiedCount = Institution::where('verification_status', '!=', 'verified')
            ->orWhere('is_verified', false)
            ->count();

        $missingLocationCount = Institution::whereNull('wilaya_id')
            ->orWhereNull('municipality_id')
            ->count();

        $duplicateGroups = DB::table('institutions')
            ->select('municipality_id', 'type', 'name', DB::raw('COUNT(*) as cnt'))
            ->whereNull('deleted_at')
            ->groupBy('municipality_id', 'type', 'name')
            ->having('cnt', '>', 1)
            ->count();

        $byWilaya = Wilaya::select('id', 'code', 'name', 'name_ar')
            ->withCount([
                'institutions as total_institutions',
                'institutions as middle_count' => fn ($q) => $q->where('type', 'middle'),
                'institutions as secondary_count' => fn ($q) => $q->where('type', 'secondary'),
                'institutions as unverified_count' => fn ($q) => $q->where('is_verified', false),
            ])
            ->orderBy('code')
            ->get();

        $byCommune = Municipality::select('id', 'wilaya_id', 'name', 'name_ar')
            ->with('wilaya:id,code,name,name_ar')
            ->whereHas('institutions')
            ->withCount([
                'institutions as total_institutions',
                'institutions as middle_count' => fn ($q) => $q->where('type', 'middle'),
                'institutions as secondary_count' => fn ($q) => $q->where('type', 'secondary'),
            ])
            ->orderByDesc('total_institutions')
            ->limit(50)
            ->get();

        $lastSync = InstitutionImportLog::latest('synced_at')->first();
        $recentAudits = InstitutionAudit::with(['institution:id,name,name_ar', 'user:id,name'])
            ->latest()
            ->limit(20)
            ->get();

        return $this->success([
            'summary' => [
                'total_institutions' => $total,
                'middle_count' => $middleCount,
                'secondary_count' => $secondaryCount,
                'unverified_count' => $unverifiedCount,
                'missing_location_count' => $missingLocationCount,
                'duplicate_groups_count' => $duplicateGroups,
            ],
            'by_wilaya' => $byWilaya,
            'top_communes' => $byCommune,
            'last_sync' => $lastSync,
            'recent_audits' => $recentAudits,
            'attribution' => 'OpenStreetMap / GeoAlgeria via data-dz.com (ODbL-1.0)',
        ], 'Institution data quality metrics retrieved successfully');
    }

    /**
     * Export institutions dataset with ODbL attribution metadata.
     *
     * GET /api/v1/institutions/export
     */
    public function export(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isSuperAdmin() || $request->user()?->isAdmin(), 403);

        $filters = $request->only(['wilaya_id', 'municipality_id', 'type', 'is_verified', 'is_active']);
        $institutions = $this->institutionService->all($filters);

        return $this->success([
            'attribution' => 'OpenStreetMap / GeoAlgeria via data-dz.com (ODbL-1.0)',
            'exported_at' => now()->toIso8601String(),
            'count' => $institutions->count(),
            'institutions' => InstitutionResource::collection($institutions),
        ], 'Institutions exported successfully');
    }

    /**
     * Admin-only controlled import of institutional records.
     *
     * POST /api/v1/institutions/import
     */
    public function import(Request $request, InstitutionImportService $importService): JsonResponse
    {
        Gate::authorize('create', Institution::class);

        $validated = $request->validate([
            'source_type' => ['required', 'string', Rule::in([
                InstitutionImportService::SOURCE_OFFICIAL_MINISTRY,
                InstitutionImportService::SOURCE_OFFICIAL_BULLETIN,
                InstitutionImportService::SOURCE_COMMUNITY,
            ])],
            'records' => ['required', 'array', 'min:1', 'max:1000'],
        ]);

        $summary = $importService->import($validated['records'], $validated['source_type']);

        return $this->success($summary, 'Institution import processed');
    }

    /**
     * Get institutions by Wilaya and Municipality.
     *
     * GET /api/v1/wilayas/{wilaya}/municipalities/{municipality}/institutions
     */
    public function getByLocation($wilayaId, $municipalityId, Request $request): JsonResponse
    {
        $municipality = Municipality::where('id', $municipalityId)
            ->where('wilaya_id', $wilayaId)
            ->first();

        if (! $municipality) {
            return $this->success(
                InstitutionResource::collection(collect()),
                'Institutions retrieved successfully'
            );
        }

        $filters = [
            'wilaya_id' => (int) $wilayaId,
            'municipality_id' => (int) $municipalityId,
            'is_active' => true,
        ];

        if ($search = trim((string) $request->query('search', ''))) {
            $filters['search'] = $search;
        }

        if ($type = trim((string) $request->query('type', ''))) {
            $filters['type'] = $type;
        }

        $institutions = $this->institutionService->all($filters);

        return $this->success(
            InstitutionResource::collection($institutions),
            'Institutions retrieved successfully'
        );
    }
}
