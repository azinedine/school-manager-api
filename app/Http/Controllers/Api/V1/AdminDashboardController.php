<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AdminDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminDashboardController extends Controller
{
    public function __construct(private AdminDashboardService $dashboard) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || $user->isManager() || $user->isSuperAdmin(), 403);

        $validated = $request->validate([
            'academic_year_id' => ['sometimes', 'nullable', 'integer', 'exists:academic_years,id'],
            'institution_id' => ['sometimes', 'nullable', 'integer', 'exists:institutions,id'],
        ]);

        return response()->json([
            'data' => $this->dashboard->getDashboard(
                $user,
                isset($validated['academic_year_id']) ? (int) $validated['academic_year_id'] : null,
                isset($validated['institution_id']) ? (int) $validated['institution_id'] : null,
            ),
        ]);
    }
}
