<?php

namespace App\Services;

use App\Models\CompetencyEvaluationAudit;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\RemediationActivity;
use App\Models\RemediationActivityStudent;
use App\Models\StudentCompetencyEvaluation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RemediationService
{
    public function listForClass(GradeClass $gradeClass): Collection
    {
        return RemediationActivity::with([
            'competency:id,code,title,title_ar',
            'teacher:id,name',
            'students.student:id,first_name,last_name,student_number',
        ])
            ->where('grade_class_id', $gradeClass->id)
            ->orderByDesc('activity_date')
            ->orderByDesc('id')
            ->get();
    }

    public function create(User $actor, GradeClass $gradeClass, array $data): RemediationActivity
    {
        $gradeClass->assertWritable();

        $validStudents = $gradeClass->students()->pluck('id')->flip();

        return DB::transaction(function () use ($actor, $gradeClass, $data, $validStudents) {
            $activity = RemediationActivity::create([
                'grade_class_id' => $gradeClass->id,
                'competency_id' => $data['competency_id'],
                'teacher_id' => $actor->id,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'activity_date' => $data['activity_date'],
                'status' => $data['status'] ?? RemediationActivity::STATUS_PLANNED,
            ]);

            // Snapshot each student's latest evaluation level for this competency
            $latestLevels = StudentCompetencyEvaluation::where('grade_class_id', $gradeClass->id)
                ->where('competency_id', $data['competency_id'])
                ->orderByDesc('term')
                ->get()
                ->unique('grade_student_id')
                ->pluck('level', 'grade_student_id');

            foreach ($data['student_ids'] as $sid) {
                if (! $validStudents->has($sid)) {
                    continue;
                }
                RemediationActivityStudent::create([
                    'remediation_activity_id' => $activity->id,
                    'grade_student_id' => $sid,
                    'initial_level' => $latestLevels->get($sid),
                ]);
            }

            return $activity->load(['competency:id,code,title,title_ar', 'teacher:id,name', 'students.student:id,first_name,last_name,student_number']);
        });
    }

    public function updateStudentProgress(User $actor, RemediationActivity $activity, GradeStudent $student, array $data): RemediationActivityStudent
    {
        $activity->gradeClass->assertWritable();

        return DB::transaction(function () use ($actor, $activity, $student, $data) {
            $entry = RemediationActivityStudent::where('remediation_activity_id', $activity->id)
                ->where('grade_student_id', $student->id)
                ->firstOrFail();

            $entry->update([
                'post_level' => $data['post_level'] ?? $entry->post_level,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $entry->notes,
                'completed' => array_key_exists('completed', $data) ? (bool) $data['completed'] : $entry->completed,
            ]);

            // Optionally sync the post-remediation level to the term evaluation with audit trail
            if (! empty($data['post_level']) && ! empty($data['term'])) {
                $existing = StudentCompetencyEvaluation::where('grade_student_id', $student->id)
                    ->where('competency_id', $activity->competency_id)
                    ->where('term', (int) $data['term'])
                    ->first();

                if ($existing && $existing->level !== $data['post_level']) {
                    CompetencyEvaluationAudit::create([
                        'evaluation_id' => $existing->id,
                        'previous_level' => $existing->level,
                        'new_level' => $data['post_level'],
                        'previous_observation' => $existing->observation,
                        'new_observation' => $existing->observation,
                        'changed_by' => $actor->id,
                        'changed_at' => now(),
                        'reason' => "Post-remediation ({$activity->title})",
                    ]);

                    $existing->update([
                        'level' => $data['post_level'],
                        'evaluated_by' => $actor->id,
                        'evaluated_at' => now(),
                    ]);
                } elseif (! $existing) {
                    $created = StudentCompetencyEvaluation::create([
                        'grade_student_id' => $student->id,
                        'grade_class_id' => $activity->grade_class_id,
                        'competency_id' => $activity->competency_id,
                        'academic_year_id' => $activity->gradeClass->academic_year_id,
                        'term' => (int) $data['term'],
                        'level' => $data['post_level'],
                        'evaluated_by' => $actor->id,
                        'evaluated_at' => now(),
                    ]);

                    CompetencyEvaluationAudit::create([
                        'evaluation_id' => $created->id,
                        'previous_level' => null,
                        'new_level' => $data['post_level'],
                        'previous_observation' => null,
                        'new_observation' => null,
                        'changed_by' => $actor->id,
                        'changed_at' => now(),
                        'reason' => "Post-remediation ({$activity->title})",
                    ]);
                }
            }

            return $entry->refresh()->load('student:id,first_name,last_name,student_number');
        });
    }
}
