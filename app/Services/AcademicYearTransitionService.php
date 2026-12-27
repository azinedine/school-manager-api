<?php

namespace App\Services;

use App\Exceptions\AcademicYearException;
use App\Models\AcademicYear;
use App\Models\AcademicYearTransition;
use App\Models\GradeClass;
use App\Models\GradeStudent;
use App\Models\StudentPromotion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Controlled academic year transition (promotion / repetition / graduation).
 *
 * Invariants:
 *  - Source records are never modified or deleted. Every carried-over student is a NEW
 *    grade_students row (in a class of the target year) pointing at the old row through
 *    previous_grade_student_id; grades, tracking, reviews and reports stay on the old row.
 *  - A source student can be carried over once (UNIQUE previous_grade_student_id) -> re-running
 *    a transition is idempotent and cannot create duplicate enrollments.
 *  - All writes happen in one DB transaction.
 */
class AcademicYearTransitionService
{
    public const ACTIONS = ['promote', 'repeat', 'graduate', 'leave'];

    /** Last level of each cycle (Algerian system). */
    private const LEVEL_MAX = ['AP' => 5, 'AM' => 4, 'AS' => 3];

    public function __construct(private AcademicYearService $years) {}

    // ------------------------------------------------------------------ preview

    public function preview(User $user, AcademicYear $from, AcademicYear $to): array
    {
        $this->assertTransitionable($from, $to);

        $classes = $this->scopedClasses($user, $from)
            ->with(['students', 'teacher:id,name'])
            ->orderBy('name')
            ->get();

        $studentIds = $classes->flatMap(fn ($c) => $c->students->pluck('id'));
        $carried = GradeStudent::whereIn('previous_grade_student_id', $studentIds)
            ->pluck('previous_grade_student_id')
            ->flip();

        $targetClasses = GradeClass::where('academic_year_id', $to->id)->get()
            ->keyBy(fn ($c) => $c->user_id.'|'.mb_strtolower($c->name));

        $warnings = [];
        if ($to->status === AcademicYear::STATUS_DRAFT) {
            $warnings[] = 'target_year_not_active';
        }
        if ($classes->isEmpty()) {
            $warnings[] = 'no_classes_in_source_year';
        }

        $totals = ['classes' => $classes->count(), 'students' => 0, 'already_transitioned' => 0];

        $previewClasses = $classes->map(function (GradeClass $class) use ($carried, $targetClasses, &$totals) {
            [$next, $final, $known] = $this->nextLevel($class->grade_level);

            $promoteName = $next ? $this->renameForLevel($class->name, $class->grade_level, $next) : null;
            $promoteTarget = $next ? [
                'name' => $promoteName,
                'grade_level' => $next,
                'existing_class_id' => $targetClasses->get($class->user_id.'|'.mb_strtolower($promoteName))?->id,
            ] : null;
            $repeatTarget = [
                'name' => $class->name,
                'grade_level' => $class->grade_level,
                'existing_class_id' => $targetClasses->get($class->user_id.'|'.mb_strtolower($class->name))?->id,
            ];

            $defaultAction = $final ? 'graduate' : 'promote';

            $students = $class->students->map(function (GradeStudent $s) use ($carried, $defaultAction, &$totals) {
                $already = $carried->has($s->id);
                $totals['students']++;
                $totals['already_transitioned'] += $already ? 1 : 0;

                return [
                    'id' => $s->id,
                    'student_number' => $s->student_number,
                    'first_name' => $s->first_name,
                    'last_name' => $s->last_name,
                    'already_transitioned' => $already,
                    'suggested_action' => $already ? null : $defaultAction,
                ];
            })->values();

            return [
                'id' => $class->id,
                'name' => $class->name,
                'subject' => $class->subject,
                'grade_level' => $class->grade_level,
                'teacher' => ['id' => $class->teacher?->id, 'name' => $class->teacher?->name],
                'is_final_level' => $final,
                'level_recognized' => $known,
                'default_action' => $defaultAction,
                'promote_target' => $promoteTarget,
                'repeat_target' => $repeatTarget,
                'students' => $students,
            ];
        })->values();

        return [
            'from_year' => ['id' => $from->id, 'name' => $from->name, 'status' => $from->status],
            'to_year' => ['id' => $to->id, 'name' => $to->name, 'status' => $to->status],
            'warnings' => $warnings,
            'totals' => $totals,
            'classes' => $previewClasses,
        ];
    }

    // ------------------------------------------------------------------ execute

    /**
     * @param  array  $payload  validated ExecuteTransitionRequest data
     */
    public function execute(User $user, AcademicYear $from, AcademicYear $to, array $payload): AcademicYearTransition
    {
        $this->assertTransitionable($from, $to);

        $wantsYearChange = ! empty($payload['activate_target']) || ! empty($payload['close_source']);
        if ($wantsYearChange && ! Gate::forUser($user)->allows('update', $from)) {
            throw new AcademicYearException(
                'Only an administrator can activate or close academic years during a transition.',
                'ACADEMIC_YEAR_FORBIDDEN',
                403
            );
        }

        try {
            return DB::transaction(function () use ($user, $from, $to, $payload) {
                $classes = $this->scopedClasses($user, $from)->with('students')->get()->keyBy('id');

                $transition = AcademicYearTransition::create([
                    'institution_id' => $from->institution_id,
                    'from_year_id' => $from->id,
                    'to_year_id' => $to->id,
                    'performed_by' => $user->id,
                ]);

                $counts = [
                    StudentPromotion::PROMOTED => 0,
                    StudentPromotion::REPEATED => 0,
                    StudentPromotion::GRADUATED => 0,
                    StudentPromotion::LEFT => 0,
                    StudentPromotion::SKIPPED => 0,
                ];
                $targetCache = [];
                $numbers = [];
                $orders = [];
                $classesCreated = 0;

                foreach ($payload['classes'] as $cfg) {
                    /** @var GradeClass|null $class */
                    $class = $classes->get($cfg['class_id']);
                    if (! $class) {
                        throw new AcademicYearException(
                            'One of the classes does not belong to the source academic year or to your scope.',
                            'TRANSITION_INVALID_CLASS'
                        );
                    }

                    [, $final] = $this->nextLevel($class->grade_level);
                    $default = $cfg['default_action'] ?? ($final ? 'graduate' : 'promote');

                    $exceptions = collect($cfg['exceptions'] ?? [])->keyBy('student_id');
                    foreach ($exceptions as $studentId => $_) {
                        if (! $class->students->contains('id', $studentId)) {
                            throw new AcademicYearException(
                                'An exception references a student that is not in the class.',
                                'TRANSITION_INVALID_STUDENT'
                            );
                        }
                    }

                    $alreadyCarried = GradeStudent::whereIn('previous_grade_student_id', $class->students->pluck('id'))
                        ->pluck('previous_grade_student_id')->flip();

                    foreach ($class->students as $student) {
                        $exception = $exceptions->get($student->id);
                        $action = $exception['action'] ?? $default;
                        $note = $exception['note'] ?? null;

                        $record = [
                            'transition_id' => $transition->id,
                            'source_student_id' => $student->id,
                            'source_class_id' => $class->id,
                            'note' => $note,
                        ];

                        if ($alreadyCarried->has($student->id)) {
                            $counts[StudentPromotion::SKIPPED]++;
                            StudentPromotion::create($record + ['outcome' => StudentPromotion::SKIPPED, 'note' => 'already_transitioned']);

                            continue;
                        }

                        if ($action === 'graduate' || $action === 'leave') {
                            $outcome = $action === 'graduate' ? StudentPromotion::GRADUATED : StudentPromotion::LEFT;
                            $counts[$outcome]++;
                            StudentPromotion::create($record + ['outcome' => $outcome]);

                            continue;
                        }

                        $kind = $action; // promote | repeat
                        $targetCfg = $cfg[$kind === 'promote' ? 'promote_target' : 'repeat_target'] ?? null;
                        $target = $this->resolveTarget($class, $to, $kind, $targetCfg, $targetCache, $classesCreated);

                        if (! isset($numbers[$target->id])) {
                            $numbers[$target->id] = $target->students()->whereNotNull('student_number')->pluck('student_number')->flip()->all();
                            $orders[$target->id] = (int) ($target->students()->max('sort_order') ?? 0);
                        }

                        if ($student->student_number !== null && isset($numbers[$target->id][$student->student_number])) {
                            $counts[StudentPromotion::SKIPPED]++;
                            StudentPromotion::create($record + [
                                'target_class_id' => $target->id,
                                'outcome' => StudentPromotion::SKIPPED,
                                'note' => 'duplicate_student_number',
                            ]);

                            continue;
                        }

                        $new = $target->students()->create([
                            'previous_grade_student_id' => $student->id,
                            'student_number' => $student->student_number,
                            'last_name' => $student->last_name,
                            'first_name' => $student->first_name,
                            'date_of_birth' => $student->date_of_birth,
                            'special_case' => $student->special_case,
                            'sort_order' => ++$orders[$target->id],
                        ]);

                        if ($student->student_number !== null) {
                            $numbers[$target->id][$student->student_number] = true;
                        }

                        $outcome = $kind === 'promote' ? StudentPromotion::PROMOTED : StudentPromotion::REPEATED;
                        $counts[$outcome]++;
                        StudentPromotion::create($record + [
                            'target_student_id' => $new->id,
                            'target_class_id' => $target->id,
                            'outcome' => $outcome,
                        ]);
                    }
                }

                if (! empty($payload['activate_target']) && ! $to->isActive()) {
                    $this->years->activate($to);
                } elseif (! empty($payload['close_source']) && $from->fresh()->isActive()) {
                    $this->years->close($from->fresh());
                }

                $transition->update(['summary' => $counts + ['classes_created' => $classesCreated]]);

                return $transition->load(['fromYear', 'toYear', 'performer:id,name']);
            });
        } catch (QueryException $e) {
            // UNIQUE(previous_grade_student_id) / UNIQUE(transition_id, source_student_id) hit by a concurrent run.
            if (str_contains(strtolower($e->getMessage()), 'unique')) {
                throw new AcademicYearException(
                    'A concurrent transition already carried over some of these students. Reload the preview and retry.',
                    'TRANSITION_CONFLICT',
                    409
                );
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------ helpers

    private function assertTransitionable(AcademicYear $from, AcademicYear $to): void
    {
        if ($from->id === $to->id) {
            throw new AcademicYearException('Source and target academic years must differ.', 'TRANSITION_INVALID_YEARS');
        }
        if ((int) $from->institution_id !== (int) $to->institution_id) {
            throw new AcademicYearException('Both academic years must belong to the same institution.', 'TRANSITION_INVALID_YEARS');
        }
        if (! in_array($from->status, [AcademicYear::STATUS_ACTIVE, AcademicYear::STATUS_CLOSED], true)) {
            throw new AcademicYearException('The source year must be active or closed.', 'TRANSITION_INVALID_YEARS');
        }
        if (! in_array($to->status, [AcademicYear::STATUS_DRAFT, AcademicYear::STATUS_ACTIVE], true)) {
            throw new AcademicYearException('The target year must be a draft or the active year.', 'TRANSITION_INVALID_YEARS');
        }
        if ($to->start_date->lte($from->start_date)) {
            throw new AcademicYearException('The target year must start after the source year.', 'TRANSITION_INVALID_YEARS');
        }
    }

    /** Admins/managers see every class of the year; teachers only their own. */
    private function scopedClasses(User $user, AcademicYear $from)
    {
        return GradeClass::query()
            ->where('academic_year_id', $from->id)
            ->when(! ($user->isSuperAdmin() || $user->isAdmin() || $user->isManager()),
                fn ($q) => $q->where('user_id', $user->id));
    }

    private function resolveTarget(
        GradeClass $source,
        AcademicYear $to,
        string $kind,
        ?array $cfg,
        array &$cache,
        int &$classesCreated
    ): GradeClass {
        $key = $source->id.'|'.$kind;
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        if (! empty($cfg['class_id'])) {
            $target = GradeClass::find($cfg['class_id']);
            if (! $target
                || (int) $target->user_id !== (int) $source->user_id
                || (int) $target->academic_year_id !== (int) $to->id) {
                throw new AcademicYearException(
                    'The chosen target class does not belong to the same teacher and the target academic year.',
                    'TRANSITION_INVALID_TARGET'
                );
            }

            return $cache[$key] = $target;
        }

        [$next] = $this->nextLevel($source->grade_level);

        if ($kind === 'promote') {
            $level = $cfg['grade_level'] ?? $next;
            $name = $cfg['name'] ?? ($next ? $this->renameForLevel($source->name, $source->grade_level, $next) : null);
            if (! $name || ! $level) {
                throw new AcademicYearException(
                    "Class {$source->name} has no next level. Provide a target class name and level to promote its students.",
                    'TRANSITION_INVALID_TARGET'
                );
            }
        } else {
            $level = $cfg['grade_level'] ?? $source->grade_level;
            $name = $cfg['name'] ?? $source->name;
        }

        $target = GradeClass::firstOrCreate(
            ['user_id' => $source->user_id, 'academic_year_id' => $to->id, 'name' => $name],
            ['subject' => $source->subject, 'grade_level' => $level, 'academic_year' => $to->name]
        );
        if ($target->wasRecentlyCreated) {
            $classesCreated++;
        }

        return $cache[$key] = $target;
    }

    /**
     * @return array{0:?string,1:bool,2:bool} [next level, is final level, level recognized]
     */
    public function nextLevel(?string $level): array
    {
        if ($level !== null && preg_match('/^\s*(\d)\s*(AP|AM|AS)(.*)$/iu', $level, $m)) {
            $n = (int) $m[1];
            $cycle = strtoupper($m[2]);
            if ($n >= self::LEVEL_MAX[$cycle]) {
                return [null, true, true];
            }

            return [($n + 1).$cycle.$m[3], false, true];
        }

        // Unknown level format: keep it editable by the user, never guess a promotion.
        return [$level, false, false];
    }

    private function renameForLevel(string $name, ?string $oldLevel, string $newLevel): string
    {
        if ($oldLevel && str_contains($name, $oldLevel)) {
            return str_replace($oldLevel, $newLevel, $name);
        }

        return $name;
    }
}
