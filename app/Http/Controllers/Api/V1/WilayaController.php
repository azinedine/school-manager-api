<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MunicipalityResource;
use App\Http\Resources\WilayaResource;
use App\Models\Wilaya;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WilayaController extends Controller
{
    use ApiResponse;

    /**
     * List supported education levels for registration.
     *
     * GET /api/v1/education-levels
     */
    public function educationLevels(): JsonResponse
    {
        return $this->success([
            [
                'value' => 'middle',
                'code' => 'CEM',
                'label_ar' => 'التعليم المتوسط (CEM)',
                'label_fr' => 'Enseignement Moyen (CEM)',
                'label_en' => 'Middle School (CEM)',
            ],
            [
                'value' => 'secondary',
                'code' => 'LYCEE',
                'label_ar' => 'التعليم الثانوي (Lycée)',
                'label_fr' => 'Enseignement Secondaire (Lycée)',
                'label_en' => 'Secondary School (Lycée)',
            ],
        ], 'Education levels retrieved successfully');
    }

    /**
     * List all wilayas with optional server-side search and institution type count filtering.
     *
     * GET /api/v1/wilayas | GET /api/wilayas
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['sometimes', 'string', Rule::in(['middle', 'secondary', 'primary', 'university', 'vocational', 'other'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $type = $validated['type'] ?? null;

        $query = Wilaya::withCount([
            'municipalities',
            'institutions' => function ($q) use ($type) {
                $q->where('is_active', true);
                if ($type) {
                    $q->where('type', $type);
                }
            },
        ])->orderBy('code');

        if ($search = trim((string) ($validated['search'] ?? ''))) {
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
     * Get municipalities (communes) for a wilaya with optional search and institution type count filtering.
     *
     * GET /api/v1/wilayas/{wilaya}/communes
     */
    public function municipalities(Wilaya $wilaya, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['sometimes', 'string', Rule::in(['middle', 'secondary', 'primary', 'university', 'vocational', 'other'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $type = $validated['type'] ?? null;

        $query = $wilaya->municipalities()
            ->withCount([
                'institutions' => function ($q) use ($type) {
                    $q->where('is_active', true);
                    if ($type) {
                        $q->where('type', $type);
                    }
                },
            ])
            ->orderBy('name');

        if ($search = trim((string) ($validated['search'] ?? ''))) {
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
