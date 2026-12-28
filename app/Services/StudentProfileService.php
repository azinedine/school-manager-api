<?php

namespace App\Services;

use App\Http\Resources\StudentAttendanceRecordResource;
use App\Http\Resources\StudentDocumentResource;
use App\Http\Resources\StudentNoteResource;
use App\Models\GradeStudent;
use App\Models\StudentAttendanceRecord;
use App\Models\StudentDocument;
use App\Models\StudentNote;
use App\Models\StudentPromotion;
use App\Models\StudentReport;
use App\Models\StudentTransfer;
use App\Models\StudentWeeklyReview;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Read model for the Student 360 profile.
 *
 * Nothing is duplicated: everything is read from the existing tables (grade_students, student_grades,
 * student_pedagogical_tracking, student_weekly_reviews, student_reports, student_promotions) plus the
 * small additive tables (attendance, notes, documents, transfers). A "student" is a grade_students row;
 * the same pupil across years is the chain linked by previous_grade_student_id.
 */
class StudentProfileService
{
    private const WITH = ['gradeClass.academicYear', 'gradeClass.teacher.institution'];

    // ------------------------------------------------------------------ directory

    public function directory(User $user, array $filters): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $query = GradeStudent::query()->with(['gradeClass.academicYear', 'gradeClass.teacher:id,name,institution_id']);

        $query->whereHas('gradeClass', function (Builder $q) use ($user, $filters) {
            if ($user->isSuperAdmin()) {
                // unrestricted
            } elseif ($user->isAdmin() || $user->isManager()) {
                abort_if($user->institution_id === null, 403);
                $q->whereHas('teacher', fn ($t) => $t->where('institution_id', $user->institution_id));
            } else {
                $q->where('user_id', $user->id);
            }
            if (! empty($filters['academic_year_id'])) {
                $q->where('academic_year_id', $filters['academic_year_id']);
            }
            if (! empty($filters['class_id'])) {
                $q->where('grade_classes.id', $filters['class_id']);
            }
        });

        if (! empty($filters['search'])) {
            $s = '%'.str_replace(['%', '_'], ['\%', '\_'], $filters['search']).'%';
            $query->where(fn ($q) => $q->where('first_name', 'like', $s)
                ->orWhere('last_name', 'like', $s)
                ->orWhere('student_number', 'like', $s));
        }

        return $query->orderBy('last_name')->orderBy('first_name')->paginate((int) ($filters['per_page'] ?? 25));
    }

    // ------------------------------------------------------------------ enrollments

    /** All enrollments of the same pupil, oldest to newest (includes $student). */
    public function enrollments(GradeStudent $student): Collection
    {
        $chain = collect([$student->loadMissing(self::WITH)]);

        $cur = $student;
        for ($i = 0; $i < 25 && $cur->previous_grade_student_id; $i++) {
            $prev = GradeStudent::with(self::WITH)->find($cur->previous_grade_student_id);
            if (! $prev) {
                break;
            }
            $chain->prepend($prev);
            $cur = $prev;
        }

        $cur = $student;
        for ($i = 0; $i < 25; $i++) {
            $next = GradeStudent::with(self::WITH)->where('previous_grade_student_id', $cur->id)->first();
            if (! $next) {
                break;
            }
            $chain->push($next);
            $cur = $next;
        }

        return $chain->values();
    }

    private function yearOf(GradeStudent $e): array
    {
        $class = $e->gradeClass;
        $year = $class->academicYear;

        return [
            'id' => $year?->id,
            'name' => $year?->name ?? $class->academic_year,
            'status' => $year?->status,
        ];
    }

    private function classOf(GradeStudent $e): array
    {
        $c = $e->gradeClass;

        return ['id' => $c->id, 'name' => $c->name, 'subject' => $c->subject, 'grade_level' => $c->grade_level];
    }

    public function permissions(User $user, GradeStudent $student): array
    {
        $gate = Gate::forUser($user);
        $locked = (bool) $student->gradeClass->academicYear?->isLocked();

        return [
            'can_manage_records' => $gate->allows('manageRecords', $student),
            'can_edit_attendance' => $gate->allows('manageRecords', $student) && ! $locked,
            'can_view_administrative_notes' => $gate->allows('manageAdministrativeNotes', $student),
            'year_locked' => $locked,
        ];
    }

    // ------------------------------------------------------------------ overview

    public function overview(User $user, GradeStudent $student): array
    {
        $chain = $this->enrollments($student);
        $ids = $chain->pluck('id');
        $current = $chain->last();
        $currentClass = $current->gradeClass;
        $institution = $currentClass->teacher?->institution;

        $academics = $this->academics($student, $chain);
        $latestEnrollment = collect($academics['enrollments'])->firstWhere('is_current', true);
        $latestTerm = collect($latestEnrollment['terms'] ?? [])->where('has_results', true)->last();
        // Fall back to the most recent graded term of any earlier year
        if (! $latestTerm) {
            foreach (array_reverse($academics['enrollments']) as $enr) {
                $t = collect($enr['terms'])->where('has_results', true)->last();
                if ($t) {
                    $latestTerm = $t + ['academic_year' => $enr['academic_year']['name']];
                    break;
                }
            }
        } else {
            $latestTerm += ['academic_year' => $latestEnrollment['academic_year']['name']];
        }

        $att = StudentAttendanceRecord::where('grade_student_id', $current->id)->get();
        $reviews = StudentWeeklyReview::whereIn('grade_student_id', $ids);
        $notes = StudentNote::whereIn('grade_student_id', $ids)->whereIn('category', [StudentNote::POSITIVE, StudentNote::NEGATIVE]);

        return [
            'student' => [
                'id' => $student->id,
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'student_number' => $student->student_number,
                'date_of_birth' => $student->date_of_birth?->toDateString(),
                'age' => $student->date_of_birth?->age,
                'special_case' => $student->special_case,
            ],
            'viewing_enrollment_id' => $student->id,
            'enrollment' => [
                'id' => $current->id,
                'is_latest' => $current->id === $student->id,
                'class' => $this->classOf($current),
                'teacher' => ['id' => $currentClass->teacher?->id, 'name' => $currentClass->teacher?->name],
                'academic_year' => $this->yearOf($current),
                'institution' => $institution ? [
                    'id' => $institution->id, 'name' => $institution->name, 'name_ar' => $institution->name_ar,
                ] : null,
                'enrolled_on' => $current->created_at?->toDateString(),
            ],
            'enrollments_count' => $chain->count(),
            'first_enrolled_on' => $chain->first()->created_at?->toDateString(),
            'performance' => $latestTerm,
            'attendance' => [
                'absences' => $att->where('type', 'absence')->count(),
                'tardiness' => $att->where('type', 'tardiness')->count(),
                'justified_absences' => $att->where('type', 'absence')->where('justified', true)->count(),
                'unjustified_absences' => $att->where('type', 'absence')->where('justified', false)->count(),
            ],
            'behavior' => [
                'reports' => StudentReport::whereIn('student_id', $ids)->count(),
                'positive_notes' => (clone $notes)->where('category', StudentNote::POSITIVE)->count(),
                'negative_notes' => (clone $notes)->where('category', StudentNote::NEGATIVE)->count(),
                'open_alerts' => (clone $reviews)->where('observation_type', '!=', StudentWeeklyReview::OBSERVATION_OK)
                    ->where('alert_resolved', false)->count(),
            ],
            'permissions' => $this->permissions($user, $student),
        ];
    }

    // ------------------------------------------------------------------ academics

    public function academics(GradeStudent $student, ?Collection $chain = null): array
    {
        $chain ??= $this->enrollments($student);
        $ids = $chain->pluck('id');
        $latestId = $chain->last()->id;

        $grades = \App\Models\StudentGrade::whereIn('grade_student_id', $ids)->get()->groupBy('grade_student_id');
        $att = StudentAttendanceRecord::whereIn('grade_student_id', $ids)->get()->groupBy('grade_student_id');

        $enrollments = $chain->map(function (GradeStudent $e) use ($grades, $att, $latestId) {
            $records = $att->get($e->id, collect());
            $terms = collect($grades->get($e->id, collect()))->sortBy('term')->map(function ($g) use ($records) {
                $has = GradeCalculator::hasResults($g->assignment, $g->exam);
                $term = [
                    'term' => $g->term,
                    'has_results' => $has,
                    'behavior' => (float) $g->behavior,
                    'applications' => (float) $g->applications,
                    'notebook' => (float) $g->notebook,
                    'assignment' => (float) $g->assignment,
                    'exam' => (float) $g->exam,
                    'absences' => $records->where('term', $g->term)->where('type', 'absence')->count(),
                    'tardiness' => $records->where('term', $g->term)->where('type', 'tardiness')->count(),
                    'continuous_assessment' => null,
                    'average' => null,
                    'remark' => null,
                ];
                if ($has) {
                    $ca = GradeCalculator::continuousAssessment(
                        (float) $g->behavior, (float) $g->applications, (float) $g->notebook,
                        $term['tardiness'], $term['absences']
                    );
                    $term['continuous_assessment'] = $ca;
                    $term['average'] = GradeCalculator::finalAverage($ca, (float) $g->assignment, (float) $g->exam);
                    $term['remark'] = GradeCalculator::remarkKey($term['average']);
                }

                return $term;
            })->values();

            $graded = $terms->where('has_results', true);

            return [
                'enrollment_id' => $e->id,
                'is_current' => $e->id === $latestId,
                'academic_year' => $this->yearOf($e),
                'class' => $this->classOf($e),
                'terms' => $terms->all(),
                'terms_with_results' => $graded->count(),
                'year_average' => $graded->isEmpty() ? null : round($graded->avg('average'), 2),
            ];
        })->values()->all();

        return [
            'enrollments' => $enrollments,
            'notes' => [
                // Documented so the UI can explain what the numbers are (and are not)
                'graded_term_rule' => 'assignment_or_exam_greater_than_zero',
                'scope' => 'classes_where_this_student_record_exists',
            ],
        ];
    }

    // ------------------------------------------------------------------ attendance

    public function attendance(User $user, GradeStudent $student): array
    {
        $chain = $this->enrollments($student);
        $byId = $chain->keyBy('id');

        $records = StudentAttendanceRecord::whereIn('grade_student_id', $chain->pluck('id'))
            ->orderByDesc('date')->orderByDesc('time')->get();

        $summarize = fn (Collection $r) => [
            'absences' => $r->where('type', 'absence')->count(),
            'tardiness' => $r->where('type', 'tardiness')->count(),
            'justified_absences' => $r->where('type', 'absence')->where('justified', true)->count(),
            'unjustified_absences' => $r->where('type', 'absence')->where('justified', false)->count(),
        ];

        $perEnrollment = $chain->map(function (GradeStudent $e) use ($records, $summarize) {
            $mine = $records->where('grade_student_id', $e->id);

            return [
                'enrollment_id' => $e->id,
                'academic_year' => $this->yearOf($e),
                'total' => $summarize($mine),
                'terms' => collect([1, 2, 3])->map(fn ($t) => ['term' => $t] + $summarize($mine->where('term', $t)))->all(),
            ];
        })->values()->all();

        return [
            'summary' => $summarize($records),
            'per_enrollment' => $perEnrollment,
            'records' => $records->map(fn ($r) => (new StudentAttendanceRecordResource($r))->resolve() + [
                'academic_year' => $this->yearOf($byId[$r->grade_student_id])['name'],
            ])->values()->all(),
            'permissions' => $this->permissions($user, $student),
        ];
    }

    // ------------------------------------------------------------------ behaviour

    public function behavior(User $user, GradeStudent $student): array
    {
        $chain = $this->enrollments($student);
        $ids = $chain->pluck('id');
        $byId = $chain->keyBy('id');
        $perm = $this->permissions($user, $student);

        $notes = StudentNote::with('author:id,name')
            ->whereIn('grade_student_id', $ids)
            ->when(! $perm['can_view_administrative_notes'], fn ($q) => $q->where('category', '!=', StudentNote::ADMINISTRATIVE))
            ->orderByDesc('noted_on')->orderByDesc('id')->get();

        $reports = StudentReport::with('teacher:id,name')
            ->whereIn('student_id', $ids)->orderByDesc('report_date')->get();

        $reviews = StudentWeeklyReview::whereIn('grade_student_id', $ids)->get();
        $issues = $reviews->where('observation_type', '!=', StudentWeeklyReview::OBSERVATION_OK)
            ->sortByDesc('week_start_date')->values();

        $mapNote = fn ($n) => (new StudentNoteResource($n))->resolve() + [
            'academic_year' => $this->yearOf($byId[$n->grade_student_id])['name'],
        ];

        return [
            'positive_notes' => $notes->where('category', StudentNote::POSITIVE)->map($mapNote)->values()->all(),
            'negative_notes' => $notes->where('category', StudentNote::NEGATIVE)->map($mapNote)->values()->all(),
            'administrative_notes' => $perm['can_view_administrative_notes']
                ? $notes->where('category', StudentNote::ADMINISTRATIVE)->map($mapNote)->values()->all()
                : null,
            'disciplinary_reports' => $reports->map(fn ($r) => [
                'id' => $r->id,
                'report_number' => $r->report_number,
                'report_date' => $r->report_date?->toDateString(),
                'academic_year' => $r->academic_year,
                'incident_description' => $r->incident_description,
                'sanctions' => $r->sanctions ?? [],
                'other_sanction' => $r->other_sanction,
                'status' => $r->status,
                'teacher' => $r->teacher?->name,
            ])->values()->all(),
            // Follow-up = weekly pedagogical review issues and whether they were resolved
            'follow_up' => [
                'weeks_reviewed' => $reviews->count(),
                'weeks_with_issues' => $issues->count(),
                'open_alerts' => $issues->where('alert_resolved', false)->count(),
                'issues' => $issues->take(50)->map(fn ($i) => [
                    'id' => $i->id,
                    'year' => $i->year,
                    'week_number' => $i->week_number,
                    'week_start_date' => $i->week_start_date?->toDateString(),
                    'observation_type' => $i->observation_type,
                    'observation_notes' => $i->observation_notes,
                    'alert_resolved' => $i->alert_resolved,
                    'resolved_at' => $i->resolved_at?->toISOString(),
                ])->values()->all(),
            ],
            'permissions' => $perm,
        ];
    }

    // ------------------------------------------------------------------ documents / history

    public function documents(User $user, GradeStudent $student): array
    {
        $chain = $this->enrollments($student);
        $ids = $chain->pluck('id');

        $docs = StudentDocument::with('uploader:id,name')->whereIn('grade_student_id', $ids)->latest()->get();
        $promotions = StudentPromotion::whereIn('source_student_id', $ids)->get()->keyBy('source_student_id');
        $transfers = StudentTransfer::with(['fromClass:id,name', 'toClass:id,name', 'performer:id,name'])
            ->whereIn('grade_student_id', $ids)->orderByDesc('created_at')->get();

        return [
            'documents' => StudentDocumentResource::collection($docs)->resolve(),
            'enrollment_history' => $chain->map(fn (GradeStudent $e) => [
                'enrollment_id' => $e->id,
                'academic_year' => $this->yearOf($e),
                'class' => $this->classOf($e),
                'teacher' => $e->gradeClass->teacher?->name,
                'enrolled_on' => $e->created_at?->toDateString(),
                // How the year ended for this student; null while the year is ongoing / no transition ran
                'outcome' => $promotions->get($e->id)?->outcome,
                'carried_from' => $e->previous_grade_student_id,
            ])->values()->all(),
            'transfers' => $transfers->map(fn ($t) => [
                'id' => $t->id,
                'date' => $t->created_at?->toISOString(),
                'from_class' => $t->fromClass?->name,
                'to_class' => $t->toClass?->name,
                'performed_by' => $t->performer?->name,
            ])->values()->all(),
            'permissions' => $this->permissions($user, $student),
        ];
    }

    // ------------------------------------------------------------------ timeline

    public function timeline(User $user, GradeStudent $student): array
    {
        $chain = $this->enrollments($student);
        $ids = $chain->pluck('id');
        $byId = $chain->keyBy('id');
        $perm = $this->permissions($user, $student);
        $events = collect();
        $year = fn ($enrId) => $this->yearOf($byId[$enrId])['name'];

        foreach ($chain as $e) {
            $events->push([
                'type' => 'enrolled', 'date' => $e->created_at?->toISOString(), 'ref' => "enr-{$e->id}",
                'academic_year' => $this->yearOf($e)['name'],
                'data' => ['class' => $e->gradeClass->name, 'grade_level' => $e->gradeClass->grade_level, 'carried_over' => (bool) $e->previous_grade_student_id],
            ]);
        }

        foreach (StudentPromotion::whereIn('source_student_id', $ids)->whereIn('outcome', ['promoted', 'repeated', 'graduated', 'left'])->get() as $p) {
            $events->push([
                'type' => $p->outcome, 'date' => $p->created_at?->toISOString(), 'ref' => "promo-{$p->id}",
                'academic_year' => $year($p->source_student_id), 'data' => ['note' => $p->note],
            ]);
        }

        foreach (StudentTransfer::with(['fromClass:id,name', 'toClass:id,name'])->whereIn('grade_student_id', $ids)->get() as $t) {
            $events->push([
                'type' => 'transferred', 'date' => $t->created_at?->toISOString(), 'ref' => "tr-{$t->id}",
                'academic_year' => $year($t->grade_student_id),
                'data' => ['from_class' => $t->fromClass?->name, 'to_class' => $t->toClass?->name],
            ]);
        }

        foreach (StudentReport::whereIn('student_id', $ids)->get() as $r) {
            $events->push([
                'type' => 'report', 'date' => $r->report_date?->toDateString(), 'ref' => "rep-{$r->id}",
                'academic_year' => $r->academic_year,
                'data' => ['report_number' => $r->report_number, 'sanctions' => $r->sanctions ?? [], 'other_sanction' => $r->other_sanction],
            ]);
        }

        $notes = StudentNote::whereIn('grade_student_id', $ids)
            ->when(! $perm['can_view_administrative_notes'], fn ($q) => $q->where('category', '!=', StudentNote::ADMINISTRATIVE))
            ->get();
        foreach ($notes as $n) {
            $events->push([
                'type' => 'note_'.$n->category, 'date' => $n->noted_on?->toDateString(), 'ref' => "note-{$n->id}",
                'academic_year' => $year($n->grade_student_id), 'data' => ['content' => $n->content],
            ]);
        }

        foreach (StudentDocument::whereIn('grade_student_id', $ids)->get() as $d) {
            $events->push([
                'type' => 'document', 'date' => $d->created_at?->toISOString(), 'ref' => "doc-{$d->id}",
                'academic_year' => $year($d->grade_student_id), 'data' => ['title' => $d->title, 'doc_type' => $d->type],
            ]);
        }

        foreach (StudentAttendanceRecord::whereIn('grade_student_id', $ids)->get() as $a) {
            $events->push([
                'type' => $a->type, 'date' => $a->date?->toDateString(), 'ref' => "att-{$a->id}",
                'academic_year' => $year($a->grade_student_id), 'data' => ['justified' => $a->justified, 'term' => $a->term],
            ]);
        }

        foreach (StudentWeeklyReview::whereIn('grade_student_id', $ids)->where('observation_type', '!=', StudentWeeklyReview::OBSERVATION_OK)->get() as $w) {
            $events->push([
                'type' => 'review_issue', 'date' => $w->week_start_date?->toDateString(), 'ref' => "rev-{$w->id}",
                'academic_year' => $year($w->grade_student_id),
                'data' => ['observation_type' => $w->observation_type, 'resolved' => $w->alert_resolved, 'notes' => $w->observation_notes],
            ]);
        }

        return [
            'events' => $events->sortByDesc(fn ($e) => $e['date'])->values()->take(500)->all(),
            'permissions' => $perm,
        ];
    }
}
