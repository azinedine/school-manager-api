<?php

namespace App\Services;

/**
 * Server-side port of the frontend grade formulas
 * (school-admin-panel/src/components/grades/shared/utils/grade-calculations.ts).
 * Keep both in sync: the profile must show the same numbers as the grade sheet.
 */
class GradeCalculator
{
    /** A term counts as "graded" only when a teacher entered an assignment or exam mark. */
    public static function hasResults(float|int|string|null $assignment, float|int|string|null $exam): bool
    {
        return (float) $assignment > 0 || (float) $exam > 0;
    }

    /** Behaviour + participation + notebook (0-5 each) + (5 - tardiness) + (5 - absences), scaled to /20. */
    public static function continuousAssessment(float $behavior, float $participation, float $notebook, int $tardiness, int $absences): float
    {
        $clamp = fn (float $v) => min(5, max(0, $v));
        $total = $clamp($behavior) + $clamp($participation) + $clamp($notebook)
            + max(0, 5 - $tardiness) + max(0, 5 - $absences);

        return round($total * 20 / 25, 2);
    }

    public static function finalAverage(float $continuous, float $assignment, float $exam): float
    {
        return round(($continuous + $assignment + $exam) / 3, 2);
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
}
