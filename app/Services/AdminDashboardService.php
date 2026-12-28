<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\AcademicYearTransition;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\StudentAttendanceRecord;
use App\Models\StudentCompetencyEvaluation;
use App\Models\StudentDocument;
use App\Models\StudentGrade;
use App\Models\StudentReport;
use App\Models\StudentTransfer;
use App\Models\StudentWeeklyReview;
use App\Models\User;
use Illuminate\Support\Collection;

class AdminDashboardService
{
    public function getDashboard(User $user, ?int $academicYearId = null, ?int $institutionId = null): array
    {
        $instId = $user->isSuperAdmin() && $institutionId !== null
            ? $institutionId
            : $user->institution_id;

        abort_if($instId === null, 403, 'Administrator is not associated with an institution.');

        $activeYear = AcademicYear::forInstitution($instId)->active()->first();
        $selectedYear = $academicYearId
            ? AcademicYear::forInstitution($instId)->find($academicYearId)
            : $activeYear;

        // Teachers & Classes in this institution
        $teachers = User::query()
            ->where('institution_id', $instId)
            ->where('role', User::ROLE_TEACHER)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'subjects', 'employment_status', 'status']);

        $teacherIds = $teachers->pluck('id');

        $classesQuery = GradeClass::query()
            ->with(['teacher:id,name', 'academicYear:id,name,status'])
            ->withCount('students')
            ->whereIn('user_id', $teacherIds);

        if ($selectedYear) {
            $classesQuery->where('academic_year_id', $selectedYear->id);
        }

        $classes = $classesQuery->orderBy('name')->get();
        $classIds = $classes->pluck('id');

        $students = GradeStudent::query()
            ->whereIn('grade_class_id', $classIds)
            ->get(['id', 'grade_class_id', 'student_number', 'first_name', 'last_name', 'created_at']);

        $studentIds = $students->pluck('id');
        $totalStudents = $students->count();

        // Attendance
        $attendanceRecords = StudentAttendanceRecord::query()
            ->whereIn('grade_student_id', $studentIds)
            ->get(['id', 'grade_student_id', 'term', 'date', 'type', 'justified', 'created_at']);

        $today = now()->toDateString();
        $todayAbsences = $attendanceRecords->where('type', 'absence')->filter(fn ($r) => $r->date?->toDateString() === $today)->count();
        $todayTardiness = $attendanceRecords->where('type', 'tardiness')->filter(fn ($r) => $r->date?->toDateString() === $today)->count();

        $totalAbsences = $attendanceRecords->where('type', 'absence')->count();
        $distinctAttendanceDays = $attendanceRecords->pluck('date')->map(fn ($d) => $d?->toDateString())->filter()->unique()->count();
        $attendanceRate = ($totalStudents > 0 && $distinctAttendanceDays > 0)
            ? round(max(0, 100 - (($totalAbsences / ($totalStudents * $distinctAttendanceDays)) * 100)), 1)
            : null;

        // Absence trends (last 14 dates with activity or last 14 days)
        $absenceTrends = $attendanceRecords
            ->groupBy(fn ($r) => $r->date?->toDateString())
            ->filter(fn ($_, $date) => ! empty($date))
            ->sortKeys()
            ->slice(-14)
            ->map(fn (Collection $group, string $date) => [
                'date' => $date,
                'absences' => $group->where('type', 'absence')->count(),
                'tardiness' => $group->where('type', 'tardiness')->count(),
                'justified' => $group->where('type', 'absence')->where('justified', true)->count(),
            ])
            ->values()
            ->all();

        // Classes with high absence rates
        $studentsByClass = $students->groupBy('grade_class_id');
        $attByStudent = $attendanceRecords->groupBy('grade_student_id');

        $highAbsenceClasses = $classes->map(function (GradeClass $cls) use ($studentsByClass, $attByStudent) {
            $clsStudents = $studentsByClass->get($cls->id, collect());
            $clsAtt = $clsStudents->flatMap(fn ($s) => $attByStudent->get($s->id, collect()));
            $absCount = $clsAtt->where('type', 'absence')->count();
            $tardCount = $clsAtt->where('type', 'tardiness')->count();
            $count = $clsStudents->count();

            return [
                'class_id' => $cls->id,
                'class_name' => $cls->name,
                'grade_level' => $cls->grade_level,
                'teacher_name' => $cls->teacher?->name,
                'students_count' => $count,
                'absences_count' => $absCount,
                'tardiness_count' => $tardCount,
                'absences_per_student' => $count > 0 ? round($absCount / $count, 2) : 0.0,
            ];
        })
            ->filter(fn ($c) => $c['absences_count'] > 0 || $c['tardiness_count'] > 0)
            ->sortByDesc('absences_per_student')
            ->take(8)
            ->values()
            ->all();

        // Academic Analytics (real graded terms only)
        $grades = StudentGrade::query()
            ->whereIn('grade_student_id', $studentIds)
            ->get();

        $computedGrades = $grades->filter(fn ($g) => GradeCalculator::hasResults($g->assignment, $g->exam))
            ->map(function (StudentGrade $g) use ($attByStudent) {
                $sAtt = $attByStudent->get($g->grade_student_id, collect())->where('term', $g->term);
                $abs = $sAtt->where('type', 'absence')->count();
                $tard = $sAtt->where('type', 'tardiness')->count();
                $ca = GradeCalculator::continuousAssessment((float) $g->behavior, (float) $g->applications, (float) $g->notebook, $tard, $abs);
                $avg = GradeCalculator::finalAverage($ca, (float) $g->assignment, (float) $g->exam);

                return [
                    'grade_student_id' => $g->grade_student_id,
                    'term' => $g->term,
                    'average' => $avg,
                    'passing' => $avg >= 10.0,
                ];
            });

        $overallAvg = $computedGrades->isEmpty() ? null : round($computedGrades->avg('average'), 2);

        $studentClassMap = $students->pluck('grade_class_id', 'id');
        $gradesByClass = $computedGrades->groupBy(fn ($g) => $studentClassMap->get($g['grade_student_id']));

        $performanceByClass = $classes->map(function (GradeClass $cls) use ($gradesByClass) {
            $clsGrades = $gradesByClass->get($cls->id, collect());
            $count = $clsGrades->count();

            return [
                'class_id' => $cls->id,
                'class_name' => $cls->name,
                'subject' => $cls->subject,
                'grade_level' => $cls->grade_level,
                'students_count' => $cls->students_count,
                'graded_entries' => $count,
                'average' => $count > 0 ? round($clsGrades->avg('average'), 2) : null,
                'passing_rate' => $count > 0 ? round(($clsGrades->where('passing', true)->count() / $count) * 100, 1) : null,
            ];
        })->filter(fn ($c) => $c['average'] !== null)->values()->all();

        $performanceBySubject = collect($performanceByClass)
            ->groupBy(fn ($c) => $c['subject'] ?: 'Unspecified')
            ->map(fn (Collection $group, string $subject) => [
                'subject' => $subject,
                'classes_count' => $group->count(),
                'average' => round($group->avg('average'), 2),
                'passing_rate' => round($group->avg('passing_rate'), 1),
            ])
            ->values()
            ->all();

        $trimesterComparisons = collect([1, 2, 3])->map(function (int $term) use ($computedGrades) {
            $termGrades = $computedGrades->where('term', $term);
            $count = $termGrades->count();

            return [
                'term' => $term,
                'graded_count' => $count,
                'average' => $count > 0 ? round($termGrades->avg('average'), 2) : null,
                'passing_rate' => $count > 0 ? round(($termGrades->where('passing', true)->count() / $count) * 100, 1) : null,
            ];
        })->all();

        // Students requiring academic support (avg < 10 or non_acquired competencies)
        $weakCompetenciesByStudent = StudentCompetencyEvaluation::query()
            ->whereIn('grade_student_id', $studentIds)
            ->where('level', StudentCompetencyEvaluation::LEVEL_NON_ACQUIRED)
            ->get(['grade_student_id', 'competency_id'])
            ->groupBy('grade_student_id');

        $classMap = $classes->keyBy('id');
        $gradesByStudent = $computedGrades->groupBy('grade_student_id');

        $studentsRequiringSupport = $students->map(function (GradeStudent $s) use ($gradesByStudent, $weakCompetenciesByStudent, $classMap) {
            $sGrades = $gradesByStudent->get($s->id, collect());
            $latestAvg = $sGrades->sortBy('term')->last()['average'] ?? null;
            $weakCount = $weakCompetenciesByStudent->get($s->id, collect())->count();

            if (($latestAvg !== null && $latestAvg < 10.0) || $weakCount > 0) {
                return [
                    'student_id' => $s->id,
                    'student_name' => "{$s->last_name} {$s->first_name}",
                    'student_number' => $s->student_number,
                    'class_name' => $classMap->get($s->grade_class_id)?->name,
                    'latest_average' => $latestAvg,
                    'weak_competencies_count' => $weakCount,
                ];
            }

            return null;
        })
            ->filter()
            ->sortBy(fn ($s) => $s['latest_average'] ?? 99)
            ->take(10)
            ->values()
            ->all();

        // Administrative Overview
        $recentEnrollments = $students->sortByDesc('created_at')->take(8)->map(fn (GradeStudent $s) => [
            'id' => $s->id,
            'name' => "{$s->last_name} {$s->first_name}",
            'student_number' => $s->student_number,
            'class_name' => $classMap->get($s->grade_class_id)?->name,
            'academic_year' => $classMap->get($s->grade_class_id)?->academicYear?->name ?? $classMap->get($s->grade_class_id)?->academic_year,
            'enrolled_at' => $s->created_at?->toISOString(),
        ])->values()->all();

        $classesByTeacher = $classes->groupBy('user_id');
        $teacherAssignments = $teachers->map(fn (User $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'subjects' => $t->subjects ?? [],
            'employment_status' => $t->employment_status ?? 'active',
            'classes_count' => $classesByTeacher->get($t->id, collect())->count(),
            'students_count' => $classesByTeacher->get($t->id, collect())->sum('students_count'),
        ])->values()->all();

        $unresolvedAlerts = StudentWeeklyReview::query()
            ->whereIn('grade_class_id', $classIds)
            ->where('observation_type', '!=', StudentWeeklyReview::OBSERVATION_OK)
            ->where('alert_resolved', false)
            ->count();

        $draftReports = StudentReport::query()
            ->where('institution_id', $instId)
            ->where('status', 'draft')
            ->count();

        $unjustifiedAbsences = $attendanceRecords
            ->where('type', 'absence')
            ->where('justified', false)
            ->count();

        $draftYearsCount = AcademicYear::forInstitution($instId)
            ->where('status', AcademicYear::STATUS_DRAFT)
            ->count();

        // Recent Activity Log
        $activity = collect();

        foreach (AcademicYearTransition::with(['fromYear:id,name', 'toYear:id,name', 'performer:id,name'])->where('institution_id', $instId)->latest()->take(5)->get() as $tr) {
            $activity->push([
                'type' => 'year_transition',
                'title' => "{$tr->fromYear?->name} → {$tr->toYear?->name}",
                'actor' => $tr->performer?->name,
                'date' => $tr->created_at?->toISOString(),
            ]);
        }

        foreach (StudentTransfer::with(['fromClass:id,name', 'toClass:id,name', 'performer:id,name'])->whereIn('grade_student_id', $studentIds)->latest()->take(5)->get() as $tf) {
            $activity->push([
                'type' => 'student_transfer',
                'title' => "{$tf->fromClass?->name} → {$tf->toClass?->name}",
                'actor' => $tf->performer?->name,
                'date' => $tf->created_at?->toISOString(),
            ]);
        }

        foreach (StudentReport::with('teacher:id,name')->where('institution_id', $instId)->latest()->take(5)->get() as $rep) {
            $activity->push([
                'type' => 'disciplinary_report',
                'title' => "#{$rep->report_number}",
                'actor' => $rep->teacher?->name,
                'date' => $rep->created_at?->toISOString(),
            ]);
        }

        foreach (StudentDocument::with('uploader:id,name')->whereIn('grade_student_id', $studentIds)->latest()->take(5)->get() as $doc) {
            $activity->push([
                'type' => 'document_upload',
                'title' => $doc->title,
                'actor' => $doc->uploader?->name,
                'date' => $doc->created_at?->toISOString(),
            ]);
        }

        // Notifications (only real, actionable alerts)
        $notifications = [];
        if (! $activeYear) {
            $notifications[] = ['category' => 'administrative', 'severity' => 'warning', 'code' => 'NO_ACTIVE_YEAR', 'count' => 1];
        }
        if ($draftYearsCount > 0) {
            $notifications[] = ['category' => 'administrative', 'severity' => 'info', 'code' => 'DRAFT_YEARS_PENDING', 'count' => $draftYearsCount];
        }
        if ($draftReports > 0) {
            $notifications[] = ['category' => 'administrative', 'severity' => 'warning', 'code' => 'DRAFT_REPORTS_PENDING', 'count' => $draftReports];
        }
        if ($todayAbsences > 0) {
            $notifications[] = ['category' => 'attendance', 'severity' => 'warning', 'code' => 'TODAY_ABSENCES', 'count' => $todayAbsences];
        }
        if ($unjustifiedAbsences > 0) {
            $notifications[] = ['category' => 'attendance', 'severity' => 'warning', 'code' => 'UNJUSTIFIED_ABSENCES', 'count' => $unjustifiedAbsences];
        }
        if (count($studentsRequiringSupport) > 0) {
            $notifications[] = ['category' => 'academic', 'severity' => 'warning', 'code' => 'STUDENTS_LOW_PERFORMANCE', 'count' => count($studentsRequiringSupport)];
        }
        if ($unresolvedAlerts > 0) {
            $notifications[] = ['category' => 'pending', 'severity' => 'info', 'code' => 'OPEN_REVIEW_ALERTS', 'count' => $unresolvedAlerts];
        }

        return [
            'general' => [
                'total_students' => $totalStudents,
                'total_teachers' => $teachers->count(),
                'total_classes' => $classes->count(),
                'active_academic_year' => $activeYear ? [
                    'id' => $activeYear->id,
                    'name' => $activeYear->name,
                    'status' => $activeYear->status,
                    'start_date' => $activeYear->start_date?->toDateString(),
                    'end_date' => $activeYear->end_date?->toDateString(),
                ] : null,
                'selected_academic_year_id' => $selectedYear?->id,
                'attendance_rate' => $attendanceRate,
                'average_performance' => $overallAvg,
            ],
            'attendance_monitoring' => [
                'today_absences' => $todayAbsences,
                'today_tardiness' => $todayTardiness,
                'trends' => $absenceTrends,
                'high_absence_classes' => $highAbsenceClasses,
            ],
            'academic_analytics' => [
                'by_class' => $performanceByClass,
                'by_subject' => $performanceBySubject,
                'trimester_comparisons' => $trimesterComparisons,
                'students_requiring_support' => $studentsRequiringSupport,
            ],
            'administrative_overview' => [
                'recent_enrollments' => $recentEnrollments,
                'teacher_assignments' => $teacherAssignments,
                'pending_operations' => [
                    'unresolved_review_alerts' => $unresolvedAlerts,
                    'draft_reports' => $draftReports,
                    'unjustified_absences' => $unjustifiedAbsences,
                    'draft_academic_years' => $draftYearsCount,
                ],
                'recent_activity' => $activity->sortByDesc('date')->take(10)->values()->all(),
            ],
            'notifications' => $notifications,
        ];
    }
}
