<?php

namespace Tests\Feature;

use App\Services\GradeCalculator;
use Tests\TestCase;

/**
 * Regression tests capturing the existing Algerian grading formulas BEFORE centralizing
 * and extending the calculation engine. Every new change must keep these exact results.
 */
class GradeCalculationRegressionTest extends TestCase
{
    public function test_continuous_assessment_regression_cases(): void
    {
        // Perfect scores, 0 tardiness, 0 absences -> (5+5+5+5+5)*20/25 = 20.0
        $this->assertSame(20.0, GradeCalculator::continuousAssessment(5, 5, 5, 0, 0));

        // 5, 4, 3 with 2 tardiness and 1 absence -> (5+4+3+3+4)*20/25 = 19*0.8 = 15.2
        $this->assertSame(15.2, GradeCalculator::continuousAssessment(5, 4, 3, 2, 1));

        // Clamping: negative or >5 inputs, >5 absences -> (0+5+2.5+0+0)*20/25 = 7.5*0.8 = 6.0
        $this->assertSame(6.0, GradeCalculator::continuousAssessment(-1, 8, 2.5, 10, 7));

        // Zeroes everywhere with 5+ absences & 5+ tardiness -> 0.0
        $this->assertSame(0.0, GradeCalculator::continuousAssessment(0, 0, 0, 5, 5));
    }

    public function test_final_average_regression_cases(): void
    {
        // Equal weights (15.2 + 14 + 16) / 3 = 15.0666... -> 15.07
        $this->assertSame(15.07, GradeCalculator::finalAverage(15.2, 14, 16));

        // (10 + 10 + 10) / 3 = 10.0
        $this->assertSame(10.0, GradeCalculator::finalAverage(10, 10, 10));

        // (12.5 + 9.5 + 11) / 3 = 11.0
        $this->assertSame(11.0, GradeCalculator::finalAverage(12.5, 9.5, 11));
    }

    public function test_remarks_thresholds_regression(): void
    {
        $this->assertSame('excellent', GradeCalculator::remarkKey(16.0));
        $this->assertSame('veryGood', GradeCalculator::remarkKey(14.0));
        $this->assertSame('good', GradeCalculator::remarkKey(12.0));
        $this->assertSame('average', GradeCalculator::remarkKey(10.0));
        $this->assertSame('poor', GradeCalculator::remarkKey(9.99));
    }
}
