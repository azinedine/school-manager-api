<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MunicipalityResource;
use App\Http\Resources\WilayaResource;
use App\Models\Wilaya;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WilayaController extends Controller
{
    use ApiResponse;

    /**
     * List all wilayas with optional server-side search.
     *
     * GET /api/v1/wilayas | GET /api/wilayas
     */
    public function index(Request $request): JsonResponse
    {
        $query = Wilaya::withCount(['municipalities', 'institutions'])
            ->orderBy('code');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('name_ar', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        return $this->success(
            WilayaResource::collection($query->get()),
            'Wilayas retrieved successfully'
        );
    }

    /**
     * Get municipalities (communes) for a wilaya with optional server-side search.
     *
     * GET /api/v1/wilayas/{wilaya}/municipalities
     * GET /api/v1/wilayas/{wilaya}/communes
     * GET /api/wilayas/{wilaya}/communes
     */
    public function municipalities(Wilaya $wilaya, Request $request): JsonResponse
    {
        $query = $wilaya->municipalities()
            ->withCount('institutions')
            ->orderBy('name');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('name_ar', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        return $this->success(
            MunicipalityResource::collection($query->get()),
            'Municipalities retrieved successfully'
        );
    }
}
