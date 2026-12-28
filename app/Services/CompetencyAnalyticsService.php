<?php

namespace App\Services;

use App\Models\GradeClass;
use App\Models\StudentCompetencyEvaluation;
use Illuminate\Support\Collection;

class CompetencyAnalyticsService
{
    public function classAnalytics(GradeClass $gradeClass, ?int $term = null, ?int $subjectId = null): array
    {
        $students = $gradeClass->students()->orderBy('sort_order')->get()->keyBy('id');
        $totalStudents = $students->count();

        $query = StudentCompetencyEvaluation::with(['competency.learningDomain.subject:id,name,name_ar'])
            ->where('grade_class_id', $gradeClass->id);

        if ($term !== null) {
            $query->where('term', $term);
        }
        if ($subjectId !== null) {
            $query->whereHas('competency.learningDomain', fn ($q) => $q->where('subject_id', $subjectId));
        }

        $evaluations = $query->get();

        $competencyStats = $evaluations->groupBy('competency_id')->map(function (Collection $group) use ($totalStudents) {
            $comp = $group->first()->competency;
            $domain = $comp->learningDomain;
            $evaluated = $group->count();

            $nonAcquired = $group->where('level', StudentCompetencyEvaluation::LEVEL_NON_ACQUIRED)->count();
            $inProgress = $group->where('level', StudentCompetencyEvaluation::LEVEL_IN_PROGRESS)->count();
            $acquired = $group->where('level', StudentCompetencyEvaluation::LEVEL_ACQUIRED)->count();
            $mastered = $group->where('level', StudentCompetencyEvaluation::LEVEL_MASTERED)->count();

            // Acquisition rate = % of evaluated students at Acquired or Mastered
            $acquiredCount = $acquired + $mastered;
            $acquisitionRate = $evaluated > 0 ? round(($acquiredCount / $evaluated) * 100, 1) : 0.0;

            return [
                'competency_id' => $comp->id,
                'code' => $comp->code,
                'title' => $comp->title,
                'title_ar' => $comp->title_ar,
                'domain' => $domain->name,
                'subject' => $domain->subject?->name,
                'total_students' => $totalStudents,
                'evaluated_count' => $evaluated,
                'distribution' => [
                    'non_acquired' => $nonAcquired,
                    'in_progress' => $inProgress,
                    'acquired' => $acquired,
                    'mastered' => $mastered,
                ],
                'acquisition_rate' => $acquisitionRate,
                'is_low_acquisition' => $evaluated > 0 && $acquisitionRate < 50.0,
            ];
        })->values();

        // Students requiring remediation (any evaluation in non_acquired or in_progress)
        $remediationStudents = $evaluations
            ->filter(fn (StudentCompetencyEvaluation $e) => in_array($e->level, [
                StudentCompetencyEvaluation::LEVEL_NON_ACQUIRED,
                StudentCompetencyEvaluation::LEVEL_IN_PROGRESS,
            ], true))
            ->groupBy('grade_student_id')
            ->map(function (Collection $group, string $studentId) use ($students) {
                $student = $students->get($studentId);
                if (! $student) {
                    return null;
                }

                return [
                    'student_id' => $student->id,
                    'student_number' => $student->student_number,
                    'first_name' => $student->first_name,
                    'last_name' => $student->last_name,
                    'weak_competencies' => $group->map(fn (StudentCompetencyEvaluation $e) => [
                        'competency_id' => $e->competency_id,
                        'title' => $e->competency->title,
                        'title_ar' => $e->competency->title_ar,
                        'level' => $e->level,
                        'term' => $e->term,
                    ])->values()->all(),
                ];
            })
            ->filter()
            ->values();

        $avgAcquisition = $competencyStats->isEmpty()
            ? null
            : round($competencyStats->avg('acquisition_rate'), 1);

        return [
            'class' => [
                'id' => $gradeClass->id,
                'name' => $gradeClass->name,
                'grade_level' => $gradeClass->grade_level,
                'total_students' => $totalStudents,
            ],
            'summary' => [
                'competencies_evaluated' => $competencyStats->count(),
                'average_acquisition_rate' => $avgAcquisition,
                'low_acquisition_count' => $competencyStats->where('is_low_acquisition', true)->count(),
                'students_needing_remediation' => $remediationStudents->count(),
            ],
            'competencies' => $competencyStats->all(),
            'low_acquisition_competencies' => $competencyStats->where('is_low_acquisition', true)->values()->all(),
            'students_requiring_remediation' => $remediationStudents->all(),
        ];
    }
}
