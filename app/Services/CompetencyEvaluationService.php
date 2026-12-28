<?php

namespace App\Services;

use App\Models\Competency;
use App\Models\CompetencyEvaluationAudit;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\StudentCompetencyEvaluation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CompetencyEvaluationService
{
    public function __construct(private StudentProfileService $profiles) {}

    public function classEvaluations(GradeClass $gradeClass, int $competencyId, int $term): Collection
    {
        $students = $gradeClass->students()->orderBy('sort_order')->get();
        $evaluations = StudentCompetencyEvaluation::with(['evaluator:id,name', 'audits.editor:id,name'])
            ->where('grade_class_id', $gradeClass->id)
            ->where('competency_id', $competencyId)
            ->where('term', $term)
            ->get()
            ->keyBy('grade_student_id');

        return $students->map(function (GradeStudent $s) use ($evaluations) {
            $ev = $evaluations->get($s->id);

            return [
                'student_id' => $s->id,
                'student_number' => $s->student_number,
                'first_name' => $s->first_name,
                'last_name' => $s->last_name,
                'evaluation' => $ev ? [
                    'id' => $ev->id,
                    'level' => $ev->level,
                    'observation' => $ev->observation,
                    'evaluated_by' => $ev->evaluator?->name,
                    'evaluated_at' => $ev->evaluated_at?->toISOString(),
                    'audits_count' => $ev->audits->count(),
                ] : null,
            ];
        });
    }

    /**
     * Save or update evaluations in bulk inside a transaction, recording an audit entry on every change.
     */
    public function bulkEvaluate(User $actor, GradeClass $gradeClass, Competency $competency, int $term, array $items, ?string $reason = null): Collection
    {
        $gradeClass->assertWritable();

        $studentIds = $gradeClass->students()->pluck('id')->flip();
        $now = now();

        return DB::transaction(function () use ($actor, $gradeClass, $competency, $term, $items, $reason, $studentIds, $now) {
            $saved = collect();

            foreach ($items as $item) {
                if (! $studentIds->has($item['grade_student_id'])) {
                    continue;
                }

                $existing = StudentCompetencyEvaluation::where('grade_student_id', $item['grade_student_id'])
                    ->where('competency_id', $competency->id)
                    ->where('term', $term)
                    ->first();

                $newObs = $item['observation'] ?? null;

                if ($existing) {
                    $changed = $existing->level !== $item['level'] || $existing->observation !== $newObs;
                    if ($changed) {
                        CompetencyEvaluationAudit::create([
                            'evaluation_id' => $existing->id,
                            'previous_level' => $existing->level,
                            'new_level' => $item['level'],
                            'previous_observation' => $existing->observation,
                            'new_observation' => $newObs,
                            'changed_by' => $actor->id,
                            'changed_at' => $now,
                            'reason' => $reason,
                        ]);

                        $existing->update([
                            'level' => $item['level'],
                            'observation' => $newObs,
                            'evaluated_by' => $actor->id,
                            'evaluated_at' => $now,
                        ]);
                    }
                    $saved->push($existing->fresh());
                } else {
                    $created = StudentCompetencyEvaluation::create([
                        'grade_student_id' => $item['grade_student_id'],
                        'grade_class_id' => $gradeClass->id,
                        'competency_id' => $competency->id,
                        'academic_year_id' => $gradeClass->academic_year_id,
                        'term' => $term,
                        'level' => $item['level'],
                        'observation' => $newObs,
                        'evaluated_by' => $actor->id,
                        'evaluated_at' => $now,
                    ]);

                    CompetencyEvaluationAudit::create([
                        'evaluation_id' => $created->id,
                        'previous_level' => null,
                        'new_level' => $item['level'],
                        'previous_observation' => null,
                        'new_observation' => $newObs,
                        'changed_by' => $actor->id,
                        'changed_at' => $now,
                        'reason' => $reason ?? 'Initial evaluation',
                    ]);

                    $saved->push($created);
                }
            }

            return $saved;
        });
    }

    /**
     * Student competency progress across terms & historical enrollments.
     */
    public function studentProgress(GradeStudent $student): array
    {
        $chain = $this->profiles->enrollments($student);
        $ids = $chain->pluck('id');
        $byId = $chain->keyBy('id');

        $evaluations = StudentCompetencyEvaluation::with([
            'competency.learningDomain.subject:id,name,name_ar',
            'competency.learningDomain.level:id,name,name_ar',
            'evaluator:id,name',
        ])
            ->whereIn('grade_student_id', $ids)
            ->orderBy('term')
            ->get();

        $byCompetency = $evaluations->groupBy('competency_id')->map(function (Collection $group) use ($byId) {
            $comp = $group->first()->competency;
            $domain = $comp->learningDomain;

            $timeline = $group->map(function (StudentCompetencyEvaluation $e) use ($byId) {
                $enr = $byId->get($e->grade_student_id);
                $yearName = $enr?->gradeClass?->academicYear?->name ?? $enr?->gradeClass?->academic_year;

                return [
                    'evaluation_id' => $e->id,
                    'academic_year' => $yearName,
                    'term' => $e->term,
                    'level' => $e->level,
                    'score' => StudentCompetencyEvaluation::LEVEL_SCORE[$e->level] ?? 0,
                    'observation' => $e->observation,
                    'evaluated_by' => $e->evaluator?->name,
                    'evaluated_at' => $e->evaluated_at?->toISOString(),
                ];
            })->sortBy(fn ($item) => [$item['academic_year'], $item['term']])->values();

            $latest = $timeline->last();

            return [
                'competency' => [
                    'id' => $comp->id,
                    'code' => $comp->code,
                    'title' => $comp->title,
                    'title_ar' => $comp->title_ar,
                    'domain' => $domain->name,
                    'domain_ar' => $domain->name_ar,
                    'subject' => $domain->subject?->name,
                    'subject_ar' => $domain->subject?->name_ar,
                    'level_name' => $domain->level?->name,
                ],
                'latest_level' => $latest['level'],
                'needs_remediation' => in_array($latest['level'], [
                    StudentCompetencyEvaluation::LEVEL_NON_ACQUIRED,
                    StudentCompetencyEvaluation::LEVEL_IN_PROGRESS,
                ], true),
                'history' => $timeline->all(),
            ];
        })->values();

        $counts = [
            'total_evaluated' => $byCompetency->count(),
            'non_acquired' => $byCompetency->where('latest_level', StudentCompetencyEvaluation::LEVEL_NON_ACQUIRED)->count(),
            'in_progress' => $byCompetency->where('latest_level', StudentCompetencyEvaluation::LEVEL_IN_PROGRESS)->count(),
            'acquired' => $byCompetency->where('latest_level', StudentCompetencyEvaluation::LEVEL_ACQUIRED)->count(),
            'mastered' => $byCompetency->where('latest_level', StudentCompetencyEvaluation::LEVEL_MASTERED)->count(),
        ];

        $difficulties = $byCompetency->filter(fn ($c) => $c['needs_remediation'])->values()->all();

        return [
            'student' => [
                'id' => $student->id,
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'student_number' => $student->student_number,
                'class_name' => $student->gradeClass->name,
                'academic_year' => $student->gradeClass->academicYear?->name ?? $student->gradeClass->academic_year,
            ],
            'summary' => $counts,
            'difficulties' => $difficulties,
            'competencies' => $byCompetency->all(),
        ];
    }
}
