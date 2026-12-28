<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive migration for centralized Grades Management:
 *  - institution_grading_rules: configurable weights & ranking policy per institution
 *  - grade_classes.coefficient: configurable subject/class coefficient (default 1.00)
 *  - grade_audits: immutable audit log of every grade change
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('institution_grading_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('continuous_weight', 4, 2)->default(1.00);
            $table->decimal('assignment_weight', 4, 2)->default(1.00);
            $table->decimal('exam_weight', 4, 2)->default(1.00);
            $table->decimal('passing_threshold', 4, 2)->default(10.00);
            $table->boolean('allow_class_ranking')->default(true);
            $table->timestamps();
        });

        Schema::table('grade_classes', function (Blueprint $table) {
            $table->decimal('coefficient', 4, 2)->default(1.00)->after('grade_level');
        });

        Schema::create('grade_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_grade_id')->constrained('student_grades')->cascadeOnDelete();
            $table->foreignUuid('grade_student_id')->constrained('grade_students')->cascadeOnDelete();
            $table->unsignedTinyInteger('term');
            $table->string('field', 30); // behavior | applications | notebook | assignment | exam
            $table->decimal('previous_value', 5, 2)->nullable();
            $table->decimal('new_value', 5, 2);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at');
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->index(['grade_student_id', 'term']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grade_audits');

        Schema::table('grade_classes', function (Blueprint $table) {
            $table->dropColumn('coefficient');
        });

        Schema::dropIfExists('institution_grading_rules');
    }
};
