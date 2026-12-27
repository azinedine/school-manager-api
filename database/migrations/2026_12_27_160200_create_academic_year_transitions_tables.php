<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive migration: audit trail of year transitions and of every per-student outcome.
 * Rollback drops only these two new tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_year_transitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->restrictOnDelete();
            $table->foreignId('from_year_id')->constrained('academic_years')->restrictOnDelete();
            $table->foreignId('to_year_id')->constrained('academic_years')->restrictOnDelete();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('summary')->nullable();
            $table->timestamps();

            $table->index(['from_year_id', 'to_year_id']);
        });

        Schema::create('student_promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transition_id')->constrained('academic_year_transitions')->cascadeOnDelete();
            $table->foreignUuid('source_student_id')->constrained('grade_students')->restrictOnDelete();
            $table->foreignUuid('target_student_id')->nullable()->constrained('grade_students')->nullOnDelete();
            $table->foreignUuid('source_class_id')->constrained('grade_classes')->restrictOnDelete();
            $table->foreignUuid('target_class_id')->nullable()->constrained('grade_classes')->nullOnDelete();
            // promoted | repeated | graduated | left | skipped
            $table->string('outcome', 20);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['transition_id', 'source_student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_promotions');
        Schema::dropIfExists('academic_year_transitions');
    }
};
