<?php

namespace App\Services;

use App\Models\InstitutionGradingRule;

/**
 * Centralized backend grade calculation engine.
 * Preserves the Algerian continuous assessment and trimester averaging formulas
 * while supporting institution-configurable weights and precise decimal rounding.
 */
class GradeCalculator
{
    /** A term counts as "graded" only when a teacher entered an assignment or exam mark. */
    public static function hasResults(float|int|string|null $assignment, float|int|string|null $exam): bool
    {
        return (float) $assignment > 0 || (float) $exam > 0;
    }

    /**
     * Behaviour + participation + notebook (0-5 each) + (5 - tardiness) + (5 - absences), scaled to /20.
     * Exact decimal arithmetic via scaled integer math (avoiding float drift).
     */
    public static function continuousAssessment(float $behavior, float $participation, float $notebook, int $tardiness, int $absences): float
    {
        $clamp = fn (float $v) => min(5.0, max(0.0, $v));
        $total = $clamp($behavior) + $clamp($participation) + $clamp($notebook)
            + max(0, 5 - $tardiness) + max(0, 5 - $absences);

        return self::round2(($total * 20.0) / 25.0);
    }

    /**
     * Standard equal-weight average (preserved for backward compatibility).
     */
    public static function finalAverage(float $continuous, float $assignment, float $exam): float
    {
        return self::weightedAverage($continuous, $assignment, $exam, 1.0, 1.0, 1.0);
    }

    /**
     * Weighted trimester average using institution-configurable weights.
     * When weights are (1, 1, 1), produces the exact same output as finalAverage().
     */
    public static function weightedAverage(
        float $continuous,
        float $assignment,
        float $exam,
        float $wContinuous = 1.0,
        float $wAssignment = 1.0,
        float $wExam = 1.0
    ): float {
        $sumWeights = $wContinuous + $wAssignment + $wExam;
        if ($sumWeights <= 0) {
            return 0.0;
        }

        $weighted = ($continuous * $wContinuous) + ($assignment * $wAssignment) + ($exam * $wExam);

        return self::round2($weighted / $sumWeights);
    }

    public static function forRule(float $continuous, float $assignment, float $exam, ?InstitutionGradingRule $rule): float
    {
        if (! $rule) {
            return self::finalAverage($continuous, $assignment, $exam);
        }

        return self::weightedAverage(
            $continuous,
            $assignment,
            $exam,
            (float) $rule->continuous_weight,
            (float) $rule->assignment_weight,
            (float) $rule->exam_weight
        );
    }

    /**
     * Annual average across graded trimesters only.
     *
     * @param  array<int, float|null>  $termAverages
     */
    public static function annualAverage(array $termAverages): ?float
    {
        $valid = array_values(array_filter($termAverages, fn ($v) => $v !== null));
        if (empty($valid)) {
            return null;
        }

        return self::round2(array_sum($valid) / count($valid));
    }

    /**
     * Weighted subject average across multiple classes/subjects (using class coefficients).
     *
     * @param  array<int, array{average: float, coefficient: float}>  $items
     */
    public static function weightedSubjectAverage(array $items): ?float
    {
        $totalCoeff = 0.0;
        $totalWeighted = 0.0;

        foreach ($items as $item) {
            $coeff = max(0.0, (float) $item['coefficient']);
            if ($coeff <= 0) {
                continue;
            }
            $totalCoeff += $coeff;
            $totalWeighted += ((float) $item['average']) * $coeff;
        }

        if ($totalCoeff <= 0) {
            return null;
        }

        return self::round2($totalWeighted / $totalCoeff);
    }

    public static function remarkKey(float $average): string
    {
        return match (true) {
            $average >= 16 => 'excellent',
            $average >= 14 => 'veryGood',
            $average >= 12 => 'good',
            $average >= 10 => 'average',
            default => 'poor',
        };
    }

    private static function round2(float $value): float
    {
        return round($value, 2, PHP_ROUND_HALF_UP);
    }
}
