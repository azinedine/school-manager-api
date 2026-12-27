<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, backward-compatible migration.
 *
 *  - grade_classes.academic_year_id (nullable): links a class to an academic year.
 *    The legacy string column `academic_year` is KEPT and still written, so old
 *    clients and old data keep working.
 *  - grade_students.previous_grade_student_id (nullable, unique): enrollment chain
 *    across years. A student carried over to a new year is a NEW row pointing at the
 *    previous year's row, so grades/tracking/reviews of the old row are never touched.
 *
 * Rollback: drops only the two new columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grade_classes', function (Blueprint $table) {
            $table->foreignId('academic_year_id')
                ->nullable()
                ->after('academic_year')
                ->constrained('academic_years')
                ->restrictOnDelete();
            $table->index(['user_id', 'academic_year_id']);
        });

        Schema::table('grade_students', function (Blueprint $table) {
            $table->foreignUuid('previous_grade_student_id')
                ->nullable()
                ->after('grade_class_id')
                ->unique()
                ->constrained('grade_students')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('grade_students', function (Blueprint $table) {
            $table->dropForeign(['previous_grade_student_id']);
            $table->dropUnique(['previous_grade_student_id']);
            $table->dropColumn('previous_grade_student_id');
        });

        Schema::table('grade_classes', function (Blueprint $table) {
            $table->dropForeign(['academic_year_id']);
            $table->dropIndex(['user_id', 'academic_year_id']);
            $table->dropColumn('academic_year_id');
        });
    }
};
