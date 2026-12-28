<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\InstitutionGradingRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GradingRuleController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $rule = InstitutionGradingRule::forInstitution($request->user()->institution_id);

        return response()->json(['data' => $rule]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || $user->isManager() || $user->isSuperAdmin(), 403, 'Administrator access required.');
        abort_if(! $user->isSuperAdmin() && $user->institution_id === null, 403);

        $validated = $request->validate([
            'continuous_weight' => ['required', 'numeric', 'min:0', 'max:10'],
            'assignment_weight' => ['required', 'numeric', 'min:0', 'max:10'],
            'exam_weight' => ['required', 'numeric', 'min:0', 'max:10'],
            'passing_threshold' => ['required', 'numeric', 'min:1', 'max:20'],
            'allow_class_ranking' => ['required', 'boolean'],
        ]);

        $sum = (float) $validated['continuous_weight'] + (float) $validated['assignment_weight'] + (float) $validated['exam_weight'];
        if ($sum <= 0) {
            return response()->json(['message' => 'At least one weight must be greater than zero.'], 422);
        }

        $instId = $user->isSuperAdmin() ? ($request->input('institution_id') ?? $user->institution_id) : $user->institution_id;
        abort_if(! $instId, 422, 'Institution ID is required.');

        $rule = InstitutionGradingRule::updateOrCreate(
            ['institution_id' => $instId],
            $validated
        );

        return response()->json(['data' => $rule]);
    }
}
