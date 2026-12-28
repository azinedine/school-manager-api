<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive migration for Competency Tracking (Algerian middle-school & general curriculum).
 * Complements numerical grades without modifying any existing tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained('subjects')->cascadeOnDelete();
            $table->foreignId('level_id')->constrained('levels')->cascadeOnDelete();
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['institution_id', 'subject_id', 'level_id']);
        });

        Schema::create('competencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learning_domain_id')->constrained('learning_domains')->cascadeOnDelete();
            $table->string('code', 40)->nullable();
            $table->string('title');
            $table->string('title_ar')->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('learning_domain_id');
        });

        Schema::create('competency_objectives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competency_id')->constrained('competencies')->cascadeOnDelete();
            $table->string('title');
            $table->string('title_ar')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('competency_id');
        });

        Schema::create('competency_criteria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competency_id')->constrained('competencies')->cascadeOnDelete();
            $table->foreignId('competency_objective_id')->nullable()->constrained('competency_objectives')->nullOnDelete();
            $table->string('title');
            $table->string('title_ar')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('competency_id');
        });

        Schema::create('student_competency_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('grade_student_id')->constrained('grade_students')->cascadeOnDelete();
            $table->foreignUuid('grade_class_id')->constrained('grade_classes')->cascadeOnDelete();
            $table->foreignId('competency_id')->constrained('competencies')->cascadeOnDelete();
            $table->foreignId('academic_year_id')->nullable()->constrained('academic_years')->nullOnDelete();
            $table->unsignedTinyInteger('term'); // 1..3
            // non_acquired | in_progress | acquired | mastered
            $table->string('level', 20);
            $table->text('observation')->nullable();
            $table->foreignId('evaluated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('evaluated_at')->nullable();
            $table->timestamps();

            $table->unique(['grade_student_id', 'competency_id', 'term'], 'unique_student_comp_term');
            $table->index(['grade_class_id', 'competency_id', 'term'], 'idx_class_comp_term');
        });

        Schema::create('competency_evaluation_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evaluation_id')->constrained('student_competency_evaluations')->cascadeOnDelete();
            $table->string('previous_level', 20)->nullable();
            $table->string('new_level', 20);
            $table->text('previous_observation')->nullable();
            $table->text('new_observation')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at');
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->index('evaluation_id');
        });

        Schema::create('remediation_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('grade_class_id')->constrained('grade_classes')->cascadeOnDelete();
            $table->foreignId('competency_id')->constrained('competencies')->cascadeOnDelete();
            $table->foreignId('teacher_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->date('activity_date');
            // planned | in_progress | completed
            $table->string('status', 20)->default('planned');
            $table->timestamps();

            $table->index(['grade_class_id', 'competency_id']);
        });

        Schema::create('remediation_activity_students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('remediation_activity_id')->constrained('remediation_activities')->cascadeOnDelete();
            $table->foreignUuid('grade_student_id')->constrained('grade_students')->cascadeOnDelete();
            $table->string('initial_level', 20)->nullable();
            $table->string('post_level', 20)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('completed')->default(false);
            $table->timestamps();

            $table->unique(['remediation_activity_id', 'grade_student_id'], 'unique_remediation_student');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remediation_activity_students');
        Schema::dropIfExists('remediation_activities');
        Schema::dropIfExists('competency_evaluation_audits');
        Schema::dropIfExists('student_competency_evaluations');
        Schema::dropIfExists('competency_criteria');
        Schema::dropIfExists('competency_objectives');
        Schema::dropIfExists('competencies');
        Schema::dropIfExists('learning_domains');
    }
};
