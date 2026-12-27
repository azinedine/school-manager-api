<?php

namespace App\Services;

use App\Exceptions\AcademicYearException;
use App\Models\AcademicYear;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AcademicYearService
{
    /**
     * List academic years visible to the user.
     * Non-super-admins are always restricted to their own institution.
     */
    public function list(User $user, array $filters = []): Collection
    {
        $query = AcademicYear::query()->withCount('gradeClasses');

        if ($user->isSuperAdmin()) {
            if (! empty($filters['institution_id'])) {
                $query->where('institution_id', $filters['institution_id']);
            }
        } else {
            if ($user->institution_id === null) {
                return collect();
            }
            $query->where('institution_id', $user->institution_id);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        } elseif (empty($filters['with_archived'])) {
            $query->where('status', '!=', AcademicYear::STATUS_ARCHIVED);
        }

        return $query->orderByDesc('start_date')->get();
    }

    public function activeFor(?int $institutionId): ?AcademicYear
    {
        if ($institutionId === null) {
            return null;
        }

        return AcademicYear::forInstitution($institutionId)->active()->first();
    }

    public function create(User $actor, array $data): AcademicYear
    {
        $institutionId = $actor->isSuperAdmin()
            ? (int) $data['institution_id']
            : (int) $actor->institution_id;

        $name = AcademicYear::normalizeName($data['name']);
        $this->assertNoConflicts($institutionId, $name, $data['start_date'], $data['end_date']);

        return DB::transaction(function () use ($actor, $institutionId, $name, $data) {
            $year = AcademicYear::create([
                'institution_id' => $institutionId,
                'name' => $name,
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'status' => AcademicYear::STATUS_DRAFT,
                'created_by' => $actor->id,
            ]);

            if (! empty($data['activate'])) {
                $year = $this->activate($year);
            }

            return $year;
        });
    }

    public function update(AcademicYear $year, array $data): AcademicYear
    {
        if ($year->isLocked()) {
            throw new AcademicYearException(
                'Closed or archived academic years cannot be edited.',
                'ACADEMIC_YEAR_LOCKED',
                423
            );
        }

        $name = isset($data['name']) ? AcademicYear::normalizeName($data['name']) : $year->name;
        $start = $data['start_date'] ?? $year->start_date->toDateString();
        $end = $data['end_date'] ?? $year->end_date->toDateString();

        if ($name !== $year->name && $year->hasRecords()) {
            // Classes copy the name into the legacy `academic_year` column; renaming would desync them.
            throw new AcademicYearException(
                'The name of an academic year that already contains records cannot be changed.',
                'ACADEMIC_YEAR_HAS_RECORDS'
            );
        }

        $this->assertNoConflicts($year->institution_id, $name, $start, $end, $year->id);

        $year->update(['name' => $name, 'start_date' => $start, 'end_date' => $end]);

        return $year->refresh();
    }

    /** draft|closed -> active. The previously active year of the institution is closed atomically. */
    public function activate(AcademicYear $year): AcademicYear
    {
        return DB::transaction(function () use ($year) {
            $year = AcademicYear::lockForUpdate()->findOrFail($year->id);

            if ($year->isActive()) {
                return $year;
            }
            if (! in_array($year->status, [AcademicYear::STATUS_DRAFT, AcademicYear::STATUS_CLOSED], true)) {
                throw new AcademicYearException('Only draft or closed academic years can be activated.', 'INVALID_STATUS_TRANSITION');
            }

            $current = AcademicYear::forInstitution($year->institution_id)
                ->active()
                ->where('id', '!=', $year->id)
                ->lockForUpdate()
                ->first();

            // Close first so the UNIQUE guard column is free before the new year takes it.
            $current?->update(['status' => AcademicYear::STATUS_CLOSED, 'closed_at' => now()]);

            $year->update(['status' => AcademicYear::STATUS_ACTIVE, 'closed_at' => null]);

            return $year->refresh();
        });
    }

    /** active -> closed (read-only). */
    public function close(AcademicYear $year): AcademicYear
    {
        if (! $year->isActive()) {
            throw new AcademicYearException('Only the active academic year can be closed.', 'INVALID_STATUS_TRANSITION');
        }

        $year->update(['status' => AcademicYear::STATUS_CLOSED, 'closed_at' => now()]);

        return $year->refresh();
    }

    /** closed -> archived. */
    public function archive(AcademicYear $year): AcademicYear
    {
        if ($year->status !== AcademicYear::STATUS_CLOSED) {
            throw new AcademicYearException('Only closed academic years can be archived. Close the year first.', 'INVALID_STATUS_TRANSITION');
        }

        $year->update(['status' => AcademicYear::STATUS_ARCHIVED, 'archived_at' => now()]);

        return $year->refresh();
    }

    /** archived -> closed. */
    public function unarchive(AcademicYear $year): AcademicYear
    {
        if ($year->status !== AcademicYear::STATUS_ARCHIVED) {
            throw new AcademicYearException('Only archived academic years can be restored.', 'INVALID_STATUS_TRANSITION');
        }

        $year->update(['status' => AcademicYear::STATUS_CLOSED, 'archived_at' => null]);

        return $year->refresh();
    }

    public function delete(AcademicYear $year): void
    {
        if ($year->isActive()) {
            throw new AcademicYearException('The active academic year cannot be deleted.', 'ACADEMIC_YEAR_ACTIVE', 409);
        }
        if ($year->hasRecords()) {
            throw new AcademicYearException(
                'This academic year contains records (classes or transitions) and cannot be deleted. Archive it instead.',
                'ACADEMIC_YEAR_HAS_RECORDS',
                409
            );
        }

        $year->delete();
    }

    /**
     * Resolve which academic year a new class must be attached to.
     *  - explicit id  : must belong to the teacher's institution and be writable
     *  - legacy name  : matched by name inside the teacher's institution
     *  - nothing      : the institution's active year
     * Returns null for legacy teachers without institution / unknown legacy names.
     */
    public function resolveForClass(User $teacher, ?int $yearId, ?string $yearName): ?AcademicYear
    {
        if ($yearId !== null) {
            $year = AcademicYear::find($yearId);
            if (! $year || $teacher->institution_id === null || (int) $year->institution_id !== (int) $teacher->institution_id) {
                throw new AcademicYearException('Academic year not found in your institution.', 'ACADEMIC_YEAR_FORBIDDEN', 403);
            }
        } elseif ($yearName !== null && $teacher->institution_id !== null) {
            $normalized = AcademicYear::normalizeName($yearName);
            $year = $normalized
                ? AcademicYear::forInstitution($teacher->institution_id)->where('name', $normalized)->first()
                : null;
        } else {
            $year = $this->activeFor($teacher->institution_id);
        }

        if ($year && $year->isLocked()) {
            throw AcademicYearException::locked();
        }

        return $year;
    }

    private function assertNoConflicts(int $institutionId, string $name, $start, $end, ?int $ignoreId = null): void
    {
        $base = AcademicYear::forInstitution($institutionId)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId));

        if ((clone $base)->where('name', $name)->exists()) {
            throw new AcademicYearException("The academic year {$name} already exists for this institution.", 'ACADEMIC_YEAR_DUPLICATE');
        }

        $overlap = (clone $base)
            ->where('start_date', '<=', $end)
            ->where('end_date', '>=', $start)
            ->first();

        if ($overlap) {
            throw new AcademicYearException(
                "The dates overlap with the academic year {$overlap->name}.",
                'ACADEMIC_YEAR_OVERLAP'
            );
        }
    }
}
