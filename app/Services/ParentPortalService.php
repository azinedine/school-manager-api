<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\GradeStudent;
use App\Models\Institution;
use App\Models\ParentMessage;
use App\Models\StudentAttendanceRecord;
use App\Models\StudentNote;
use App\Models\StudentReport;
use App\Models\StudentWeeklyReview;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Read/communication service for the Parent Portal.
 *
 * Security invariants:
 *  - Only explicitly linked children (via parent_student_links) are ever queried.
 *  - Administrative notes (StudentNote::ADMINISTRATIVE) and draft disciplinary reports
 *    are strictly stripped so parents never see internal staff-only notes.
 *  - Messaging enforces Institution::allow_parent_messaging.
 */
class ParentPortalService
{
    public function __construct(
        private StudentProfileService $profiles,
        private CompetencyEvaluationService $competencies,
    ) {}

    public function children(User $parent): Collection
    {
        $linked = $parent->linkedChildren()
            ->with(['gradeClass.academicYear', 'gradeClass.teacher.institution'])
            ->get();

        return $linked->map(function (GradeStudent $s) {
            $chain = $this->profiles->enrollments($s);
            $latest = $chain->last();
            $cls = $latest->gradeClass;
            $inst = $cls->teacher?->institution;

            return [
                'id' => $latest->id,
                'first_name' => $latest->first_name,
                'last_name' => $latest->last_name,
                'student_number' => $latest->student_number,
                'date_of_birth' => $latest->date_of_birth?->toDateString(),
                'relationship' => $s->pivot?->relationship ?? 'guardian',
                'class' => [
                    'id' => $cls->id,
                    'name' => $cls->name,
                    'grade_level' => $cls->grade_level,
                    'subject' => $cls->subject,
                ],
                'academic_year' => [
                    'id' => $cls->academicYear?->id,
                    'name' => $cls->academicYear?->name ?? $cls->academic_year,
                    'status' => $cls->academicYear?->status,
                ],
                'institution' => $inst ? [
                    'id' => $inst->id,
                    'name' => $inst->name,
                    'name_ar' => $inst->name_ar,
                    'allow_parent_messaging' => (bool) $inst->allow_parent_messaging,
                ] : null,
                'teacher' => $cls->teacher ? ['id' => $cls->teacher->id, 'name' => $cls->teacher->name] : null,
            ];
        })->values();
    }

    public function childOverview(User $parent, GradeStudent $student): array
    {
        $chain = $this->profiles->enrollments($student);
        $ids = $chain->pluck('id');
        $current = $chain->last();
        $cls = $current->gradeClass;
        $inst = $cls->teacher?->institution;

        $academics = $this->profiles->academics($student, $chain);
        $latestEnrollment = collect($academics['enrollments'])->firstWhere('is_current', true);
        $latestTerm = collect($latestEnrollment['terms'] ?? [])->where('has_results', true)->last();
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
        $notes = StudentNote::whereIn('grade_student_id', $ids)
            ->whereIn('category', [StudentNote::POSITIVE, StudentNote::NEGATIVE]);

        return [
            'student' => [
                'id' => $current->id,
                'first_name' => $current->first_name,
                'last_name' => $current->last_name,
                'student_number' => $current->student_number,
                'date_of_birth' => $current->date_of_birth?->toDateString(),
            ],
            'enrollment' => [
                'class' => ['id' => $cls->id, 'name' => $cls->name, 'grade_level' => $cls->grade_level, 'subject' => $cls->subject],
                'teacher' => $cls->teacher ? ['id' => $cls->teacher->id, 'name' => $cls->teacher->name] : null,
                'academic_year' => [
                    'id' => $cls->academicYear?->id,
                    'name' => $cls->academicYear?->name ?? $cls->academic_year,
                    'status' => $cls->academicYear?->status,
                ],
                'institution' => $inst ? [
                    'id' => $inst->id, 'name' => $inst->name, 'name_ar' => $inst->name_ar,
                    'allow_parent_messaging' => (bool) $inst->allow_parent_messaging,
                ] : null,
            ],
            'performance' => $latestTerm,
            'attendance' => [
                'absences' => $att->where('type', 'absence')->count(),
                'tardiness' => $att->where('type', 'tardiness')->count(),
                'justified_absences' => $att->where('type', 'absence')->where('justified', true)->count(),
                'unjustified_absences' => $att->where('type', 'absence')->where('justified', false)->count(),
            ],
            'behavior' => [
                'positive_notes' => (clone $notes)->where('category', StudentNote::POSITIVE)->count(),
                'negative_notes' => (clone $notes)->where('category', StudentNote::NEGATIVE)->count(),
                // Only finalized disciplinary reports are visible to parents
                'disciplinary_reports' => StudentReport::whereIn('student_id', $ids)->where('status', 'finalized')->count(),
                'open_alerts' => StudentWeeklyReview::whereIn('grade_student_id', $ids)
                    ->where('observation_type', '!=', StudentWeeklyReview::OBSERVATION_OK)
                    ->where('alert_resolved', false)
                    ->count(),
            ],
        ];
    }

    public function childAcademics(GradeStudent $student): array
    {
        $academics = $this->profiles->academics($student);
        $competencyProgress = $this->competencies->studentProgress($student);
        $chain = $this->profiles->enrollments($student);
        $ids = $chain->pluck('id');

        // Teacher observations (weekly reviews + positive/negative notes — never administrative)
        $observations = StudentWeeklyReview::whereIn('grade_student_id', $ids)
            ->whereNotNull('observation_notes')
            ->orderByDesc('week_start_date')
            ->take(20)
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'date' => $r->week_start_date?->toDateString(),
                'observation_type' => $r->observation_type,
                'notes' => $r->observation_notes,
            ]);

        return [
            'academics' => $academics,
            'competencies' => $competencyProgress,
            'teacher_observations' => $observations->values()->all(),
        ];
    }

    public function childAttendance(User $parent, GradeStudent $student): array
    {
        $data = $this->profiles->attendance($parent, $student);
        // Ensure parent never gets edit flags
        $data['permissions'] = [
            'can_manage_records' => false,
            'can_edit_attendance' => false,
            'can_view_administrative_notes' => false,
            'year_locked' => true,
        ];

        return $data;
    }

    public function childBehavior(GradeStudent $student): array
    {
        $chain = $this->profiles->enrollments($student);
        $ids = $chain->pluck('id');
        $byId = $chain->keyBy('id');

        // Strictly exclude administrative notes
        $notes = StudentNote::with('author:id,name')
            ->whereIn('grade_student_id', $ids)
            ->whereIn('category', [StudentNote::POSITIVE, StudentNote::NEGATIVE])
            ->orderByDesc('noted_on')
            ->get();

        // Only finalized disciplinary reports
        $reports = StudentReport::with('teacher:id,name')
            ->whereIn('student_id', $ids)
            ->where('status', 'finalized')
            ->orderByDesc('report_date')
            ->get();

        $reviews = StudentWeeklyReview::whereIn('grade_student_id', $ids)
            ->where('observation_type', '!=', StudentWeeklyReview::OBSERVATION_OK)
            ->orderByDesc('week_start_date')
            ->take(30)
            ->get();

        $mapNote = fn (StudentNote $n) => [
            'id' => $n->id,
            'category' => $n->category,
            'content' => $n->content,
            'noted_on' => $n->noted_on?->toDateString(),
            'author' => $n->author?->name,
            'academic_year' => $byId->get($n->grade_student_id)?->gradeClass?->academicYear?->name
                ?? $byId->get($n->grade_student_id)?->gradeClass?->academic_year,
        ];

        return [
            'positive_notes' => $notes->where('category', StudentNote::POSITIVE)->map($mapNote)->values()->all(),
            'negative_notes' => $notes->where('category', StudentNote::NEGATIVE)->map($mapNote)->values()->all(),
            'disciplinary_reports' => $reports->map(fn ($r) => [
                'id' => $r->id,
                'report_number' => $r->report_number,
                'report_date' => $r->report_date?->toDateString(),
                'academic_year' => $r->academic_year,
                'incident_description' => $r->incident_description,
                'sanctions' => $r->sanctions ?? [],
                'other_sanction' => $r->other_sanction,
                'teacher' => $r->teacher?->name,
            ])->values()->all(),
            'review_alerts' => $reviews->map(fn ($w) => [
                'id' => $w->id,
                'week_start_date' => $w->week_start_date?->toDateString(),
                'observation_type' => $w->observation_type,
                'observation_notes' => $w->observation_notes,
                'alert_resolved' => $w->alert_resolved,
            ])->values()->all(),
        ];
    }

    public function childReport(User $parent, GradeStudent $student): array
    {
        return [
            'overview' => $this->childOverview($parent, $student),
            'academics' => $this->profiles->academics($student),
            'attendance' => $this->childAttendance($parent, $student)['summary'],
            'competencies' => $this->competencies->studentProgress($student)['summary'],
            'generated_at' => now()->toISOString(),
        ];
    }

    public function notifications(User $parent): array
    {
        $children = $parent->linkedChildren()->get();
        if ($children->isEmpty()) {
            return [];
        }

        $allIds = $children->flatMap(fn ($c) => $this->profiles->enrollments($c)->pluck('id'))->unique();
        $notifications = [];

        $unjustified = StudentAttendanceRecord::whereIn('grade_student_id', $allIds)
            ->where('type', 'absence')->where('justified', false)->count();
        if ($unjustified > 0) {
            $notifications[] = ['type' => 'attendance', 'severity' => 'warning', 'code' => 'UNJUSTIFIED_ABSENCES', 'count' => $unjustified];
        }

        $reports = StudentReport::whereIn('student_id', $allIds)->where('status', 'finalized')->count();
        if ($reports > 0) {
            $notifications[] = ['type' => 'behavior', 'severity' => 'warning', 'code' => 'DISCIPLINARY_REPORTS', 'count' => $reports];
        }

        $alerts = StudentWeeklyReview::whereIn('grade_student_id', $allIds)
            ->where('observation_type', '!=', StudentWeeklyReview::OBSERVATION_OK)
            ->where('alert_resolved', false)->count();
        if ($alerts > 0) {
            $notifications[] = ['type' => 'academic', 'severity' => 'info', 'code' => 'OPEN_WEEKLY_ALERTS', 'count' => $alerts];
        }

        return $notifications;
    }

    public function announcements(User $parent): Collection
    {
        $instIds = $this->parentInstitutionIds($parent);
        if ($instIds->isEmpty()) {
            return collect();
        }

        return Announcement::with('author:id,name')
            ->whereIn('institution_id', $instIds)
            ->whereIn('audience', ['all', 'parents'])
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->take(30)
            ->get()
            ->map(fn (Announcement $a) => [
                'id' => $a->id,
                'title' => $a->title,
                'body' => $a->body,
                'audience' => $a->audience,
                'author' => $a->author?->name,
                'published_at' => ($a->published_at ?? $a->created_at)?->toISOString(),
            ]);
    }

    public function messages(User $parent): array
    {
        $instIds = $this->parentInstitutionIds($parent);
        $institution = $instIds->isNotEmpty() ? Institution::find($instIds->first()) : null;
        $allowed = $institution ? (bool) $institution->allow_parent_messaging : false;

        $messages = ParentMessage::with(['sender:id,name,role', 'recipient:id,name,role', 'student:id,first_name,last_name'])
            ->where('parent_id', $parent->id)
            ->orderByDesc('created_at')
            ->take(50)
            ->get()
            ->map(fn (ParentMessage $m) => [
                'id' => $m->id,
                'subject' => $m->subject,
                'body' => $m->body,
                'sender' => ['id' => $m->sender?->id, 'name' => $m->sender?->name, 'role' => $m->sender?->role],
                'recipient' => $m->recipient ? ['id' => $m->recipient->id, 'name' => $m->recipient->name] : null,
                'student' => $m->student ? ['id' => $m->student->id, 'name' => "{$m->student->last_name} {$m->student->first_name}"] : null,
                'read_at' => $m->read_at?->toISOString(),
                'created_at' => $m->created_at?->toISOString(),
            ]);

        return [
            'messaging_enabled' => $allowed,
            'messages' => $messages->values()->all(),
        ];
    }

    public function sendMessage(User $parent, array $data): ParentMessage
    {
        $instId = $this->parentInstitutionIds($parent)->first() ?? $parent->institution_id;
        $institution = $instId ? Institution::find($instId) : null;

        abort_if(! $institution || ! $institution->allow_parent_messaging, 403, 'Parent messaging is disabled by institution policy.');

        if (! empty($data['grade_student_id'])) {
            $student = GradeStudent::findOrFail($data['grade_student_id']);
            abort_unless((new \App\Policies\ParentChildPolicy)->accessChild($parent, $student), 403, 'Student is not linked to this parent.');
        }

        return ParentMessage::create([
            'institution_id' => $institution->id,
            'parent_id' => $parent->id,
            'recipient_id' => $data['recipient_id'] ?? null,
            'grade_student_id' => $data['grade_student_id'] ?? null,
            'sender_id' => $parent->id,
            'subject' => $data['subject'],
            'body' => $data['body'],
        ])->load(['sender:id,name,role', 'recipient:id,name,role', 'student:id,first_name,last_name']);
    }

    private function parentInstitutionIds(User $parent): Collection
    {
        $ids = $parent->linkedChildren()
            ->with('gradeClass.teacher')
            ->get()
            ->map(fn ($s) => $s->gradeClass?->teacher?->institution_id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty() && $parent->institution_id) {
            return collect([$parent->institution_id]);
        }

        return $ids;
    }
}
