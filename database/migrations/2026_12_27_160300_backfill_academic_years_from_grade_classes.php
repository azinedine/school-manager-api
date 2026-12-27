<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data backfill (non-destructive, idempotent).
 *
 * For every existing grade class whose teacher belongs to an institution and whose
 * legacy `academic_year` string looks like "2025-2026" / "2025/2026":
 *   1. create the matching academic_years row for that institution (if missing),
 *   2. set grade_classes.academic_year_id.
 *
 * Nothing is deleted or overwritten: the legacy string column is untouched and classes
 * that cannot be mapped (teacher without institution, unparseable string) stay NULL
 * and keep working through the legacy string filter.
 *
 * Per institution, the year containing today's date becomes `active`; if none does,
 * the most recent year that has already started is activated; others become `closed`.
 *
 * Rollback: clears academic_year_id only. The created academic_years rows are removed
 * together with the table by the earlier migration's rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('grade_classes')
            ->join('users', 'users.id', '=', 'grade_classes.user_id')
            ->whereNull('grade_classes.academic_year_id')
            ->whereNotNull('users.institution_id')
            ->select('users.institution_id', 'grade_classes.academic_year')
            ->distinct()
            ->get();

        $now = now();
        $touchedInstitutions = [];

        foreach ($rows as $row) {
            if (! preg_match('/^(\d{4})\s*[-\/]\s*(\d{4})$/', trim($row->academic_year), $m)) {
                continue;
            }
            $start = (int) $m[1];
            $end = (int) $m[2];
            if ($end !== $start + 1) {
                continue;
            }

            $name = "{$start}/{$end}";

            $exists = DB::table('academic_years')
                ->where('institution_id', $row->institution_id)
                ->where('name', $name)
                ->exists();

            if (! $exists) {
                DB::table('academic_years')->insert([
                    'institution_id' => $row->institution_id,
                    'name' => $name,
                    'start_date' => "{$start}-09-01",
                    'end_date' => "{$end}-07-31",
                    'status' => 'closed',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $touchedInstitutions[$row->institution_id] = true;
        }

        // Link classes (user -> institution -> year by name, tolerant of "-" or "/")
        $classes = DB::table('grade_classes')
            ->join('users', 'users.id', '=', 'grade_classes.user_id')
            ->whereNull('grade_classes.academic_year_id')
            ->whereNotNull('users.institution_id')
            ->select('grade_classes.id', 'grade_classes.academic_year', 'users.institution_id')
            ->get();

        foreach ($classes as $class) {
            if (! preg_match('/^(\d{4})\s*[-\/]\s*(\d{4})$/', trim($class->academic_year), $m)) {
                continue;
            }
            $yearId = DB::table('academic_years')
                ->where('institution_id', $class->institution_id)
                ->where('name', "{$m[1]}/{$m[2]}")
                ->value('id');

            if ($yearId) {
                DB::table('grade_classes')->where('id', $class->id)->update(['academic_year_id' => $yearId]);
            }
        }

        // Pick the active year per touched institution (only if it has none yet).
        $today = $now->toDateString();
        foreach (array_keys($touchedInstitutions) as $institutionId) {
            $hasActive = DB::table('academic_years')
                ->where('institution_id', $institutionId)->where('status', 'active')->exists();
            if ($hasActive) {
                continue;
            }

            $candidate = DB::table('academic_years')
                ->where('institution_id', $institutionId)
                ->where('start_date', '<=', $today)
                ->orderByDesc('start_date')
                ->first();

            if ($candidate) {
                DB::table('academic_years')->where('id', $candidate->id)->update([
                    'status' => 'active',
                    'active_institution_id' => $institutionId,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('grade_classes')->whereNotNull('academic_year_id')->update(['academic_year_id' => null]);
    }
};
