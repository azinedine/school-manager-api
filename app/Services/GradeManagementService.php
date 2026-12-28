<?php

namespace App\Services;

use App\Models\GradeAudit;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\InstitutionGradingRule;
use App\Models\StudentAttendanceRecord;
use App\Models\StudentGrade;
use App\Models\User;
use Illuminate\Support\Collection;

class GradeManagementService
{
    public const TRACKED_FIELDS = ['behavior', 'applications', 'notebook', 'assignment', 'exam'];

    public function ruleForClass(GradeClass $gradeClass): InstitutionGradingRule
    {
        return InstitutionGradingRule::forInstitution($gradeClass->teacher?->institution_id);
    }

    /**
     * Build the enriched grade sheet for a class & term, with server-computed averages.
     */
    public function classSheet(GradeClass $gradeClass, int $term): array
    {
        $rule = $this->ruleForClass($gradeClass);

        $students = $gradeClass->students()
            ->with([
                'grades' => fn ($q) => $q->where('term', $term),
                'pedagogicalTracking' => fn ($q) => $q->where('term', $term),
            ])
            ->withCount('reports')
            ->orderBy('sort_order')
            ->get();

        $attByStudent = StudentAttendanceRecord::whereIn('grade_student_id', $students->pluck('id'))
            ->where('term', $term)
            ->get()
            ->groupBy('grade_student_id');

        $auditCounts = GradeAudit::whereIn('grade_student_id', $students->pluck('id'))
            ->where('term', $term)
            ->selectRaw('grade_student_id, count(*) as cnt')
            ->groupBy('grade_student_id')
            ->pluck('cnt', 'grade_student_id');

        return $students->map(function (GradeStudent $student) use ($term, $rule, $attByStudent, $auditCounts) {
            $grades = $student->grades->first() ?? $student->getOrCreateTermGrades($term);
            $tracking = $student->pedagogicalTracking->first() ?? $student->getOrCreateTermTracking($term);

            $att = $attByStudent->get($student->id, collect());
            $absences = $att->where('type', 'absence')->count();
            $tardiness = $att->where('type', 'tardiness')->count();

            $ca = GradeCalculator::continuousAssessment(
                (float) $grades->behavior,
                (float) $grades->applications,
                (float) $grades->notebook,
                $tardiness,
                $absences
            );

            $finalAvg = GradeCalculator::forRule($ca, (float) $grades->assignment, (float) $grades->exam, $rule);

            return [
                'id' => $student->id,
                'student_number' => $student->student_number,
                'last_name' => $student->last_name,
                'first_name' => $student->first_name,
                'date_of_birth' => $student->date_of_birth?->format('Y-m-d'),
                'special_case' => $student->special_case,
                'sort_order' => $student->sort_order,
                'behavior' => (float) $grades->behavior,
                'applications' => (float) $grades->applications,
                'notebook' => (float) $grades->notebook,
                'assignment' => (float) $grades->assignment,
                'exam' => (float) $grades->exam,
                // Server-computed fields
                'absences' => $absences,
                'tardiness' => $tardiness,
                'continuous_assessment' => $ca,
                'final_average' => $finalAvg,
                'has_results' => GradeCalculator::hasResults($grades->assignment, $grades->exam),
                'remark' => GradeCalculator::remarkKey($finalAvg),
                'audits_count' => (int) ($auditCounts->get($student->id) ?? 0),
                // Pedagogical tracking
                'oral_interrogation' => $tracking->oral_interrogation,
                'notebook_checked' => $tracking->notebook_checked,
                'last_interrogation_at' => $tracking->last_interrogation_at?->toISOString(),
                'last_notebook_check_at' => $tracking->last_notebook_check_at?->toISOString(),
                'reports_count' => $student->reports_count,
            ];
        })->all();
    }

    /**
     * Update a student's term grade and log an audit entry for every changed field.
     */
    public function updateStudentGrade(User $actor, GradeStudent $student, int $term, array $fields, ?string $reason = null): StudentGrade
    {
        $existing = $student->grades()->where('term', $term)->first();
        $now = now();

        $grade = $student->grades()->updateOrCreate(['term' => $term], $fields);

        foreach (self::TRACKED_FIELDS as $field) {
            if (! array_key_exists($field, $fields)) {
                continue;
            }
            $prev = $existing ? (float) $existing->{$field} : null;
            $next = (float) $fields[$field];

            if ($prev === null || abs($prev - $next) > 0.0001) {
                GradeAudit::create([
                    'student_grade_id' => $grade->id,
                    'grade_student_id' => $student->id,
                    'term' => $term,
                    'field' => $field,
                    'previous_value' => $prev,
                    'new_value' => $next,
                    'changed_by' => $actor->id,
                    'changed_at' => $now,
                    'reason' => $reason,
                ]);
            }
        }

        return $grade;
    }

    /**
     * Class performance report: trimester comparisons, subject average, and ranking (when permitted).
     */
    public function classReport(GradeClass $gradeClass): array
    {
        $rule = $this->ruleForClass($gradeClass);
        $students = $gradeClass->students()->with('grades')->orderBy('sort_order')->get();
        $attAll = StudentAttendanceRecord::whereIn('grade_student_id', $students->pluck('id'))
            ->get()
            ->groupBy('grade_student_id');

        $rows = $students->map(function (GradeStudent $s) use ($rule, $attAll) {
            $sAtt = $attAll->get($s->id, collect());
            $termAvgs = [];

            foreach ([1, 2, 3] as $term) {
                $g = $s->grades->firstWhere('term', $term);
                if (! $g || ! GradeCalculator::hasResults($g->assignment, $g->exam)) {
                    $termAvgs[$term] = null;

                    continue;
                }
                $tAtt = $sAtt->where('term', $term);
                $ca = GradeCalculator::continuousAssessment(
                    (float) $g->behavior,
                    (float) $g->applications,
                    (float) $g->notebook,
                    $tAtt->where('type', 'tardiness')->count(),
                    $tAtt->where('type', 'absence')->count()
                );
                $termAvgs[$term] = GradeCalculator::forRule($ca, (float) $g->assignment, (float) $g->exam, $rule);
            }

            $annual = GradeCalculator::annualAverage($termAvgs);

            return [
                'student_id' => $s->id,
                'student_number' => $s->student_number,
                'student_name' => "{$s->last_name} {$s->first_name}",
                'term_1' => $termAvgs[1],
                'term_2' => $termAvgs[2],
                'term_3' => $termAvgs[3],
                'annual_average' => $annual,
                'remark' => $annual !== null ? GradeCalculator::remarkKey($annual) : null,
                'rank' => null,
            ];
        });

        // Compute ranking only when institution policy permits
        if ($rule->allow_class_ranking) {
            $ranked = $rows->filter(fn ($r) => $r['annual_average'] !== null)
                ->sortByDesc('annual_average')
                ->values();

            $ranks = [];
            $pos = 0;
            $prevAvg = null;
            foreach ($ranked as $idx => $item) {
                if ($prevAvg === null || abs($item['annual_average'] - $prevAvg) > 0.0001) {
                    $pos = $idx + 1;
                    $prevAvg = $item['annual_average'];
                }
                $ranks[$item['student_id']] = $pos;
            }

            $rows = $rows->map(function ($r) use ($ranks) {
                $r['rank'] = $ranks[$r['student_id']] ?? null;

                return $r;
            });
        }

        $trimesterStats = collect([1, 2, 3])->map(function ($term) use ($rows, $rule) {
            $vals = $rows->pluck("term_{$term}")->filter(fn ($v) => $v !== null);

            return [
                'term' => $term,
                'graded_count' => $vals->count(),
                'average' => $vals->isEmpty() ? null : round($vals->avg(), 2),
                'passing_rate' => $vals->isEmpty() ? null : round(($vals->filter(fn ($v) => $v >= $rule->passing_threshold)->count() / $vals->count()) * 100, 1),
            ];
        })->all();

        $annualVals = $rows->pluck('annual_average')->filter(fn ($v) => $v !== null);

        return [
            'class' => [
                'id' => $gradeClass->id,
                'name' => $gradeClass->name,
                'subject' => $gradeClass->subject,
                'grade_level' => $gradeClass->grade_level,
                'coefficient' => (float) ($gradeClass->coefficient ?? 1.0),
                'academic_year' => $gradeClass->academicYear?->name ?? $gradeClass->academic_year,
            ],
            'rules' => [
                'continuous_weight' => (float) $rule->continuous_weight,
                'assignment_weight' => (float) $rule->assignment_weight,
                'exam_weight' => (float) $rule->exam_weight,
                'passing_threshold' => (float) $rule->passing_threshold,
                'allow_class_ranking' => (bool) $rule->allow_class_ranking,
            ],
            'summary' => [
                'total_students' => $rows->count(),
                'class_annual_average' => $annualVals->isEmpty() ? null : round($annualVals->avg(), 2),
                'passing_rate' => $annualVals->isEmpty() ? null : round(($annualVals->filter(fn ($v) => $v >= $rule->passing_threshold)->count() / $annualVals->count()) * 100, 1),
            ],
            'trimester_comparisons' => $trimesterStats,
            'students' => $rows->values()->all(),
        ];
    }
}
