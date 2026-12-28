<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive migration for the Student 360 profile. Creates 4 new tables, touches nothing existing.
 * Rollback drops only these tables.
 *
 *  - student_attendance_records : server-side absences/tardiness (previously browser-only)
 *  - student_notes              : positive/negative observations and restricted administrative notes
 *  - student_documents          : uploaded documents (private disk)
 *  - student_transfers          : log of class-to-class transfers
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_attendance_records', function (Blueprint $table) {
            // Client-generated UUID is accepted so the existing browser store can write through idempotently.
            $table->uuid('id')->primary();
            $table->foreignUuid('grade_student_id')->constrained('grade_students')->cascadeOnDelete();
            $table->unsignedTinyInteger('term'); // 1..3
            $table->date('date');
            $table->string('time', 5)->nullable(); // HH:mm
            $table->string('type', 12); // absence | tardiness
            $table->boolean('justified')->default(false);
            $table->string('justification_reason')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['grade_student_id', 'term']);
            $table->index(['grade_student_id', 'date']);
        });

        Schema::create('student_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('grade_student_id')->constrained('grade_students')->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            // positive | negative | administrative (administrative = staff only)
            $table->string('category', 20);
            $table->text('content');
            $table->date('noted_on');
            $table->timestamps();

            $table->index(['grade_student_id', 'category']);
        });

        Schema::create('student_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('grade_student_id')->constrained('grade_students')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            // certificate | identity | medical | transfer | other
            $table->string('type', 20);
            $table->string('title');
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->timestamps();

            $table->index('grade_student_id');
        });

        Schema::create('student_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('grade_student_id')->constrained('grade_students')->cascadeOnDelete();
            $table->foreignUuid('from_class_id')->nullable()->constrained('grade_classes')->nullOnDelete();
            $table->foreignUuid('to_class_id')->nullable()->constrained('grade_classes')->nullOnDelete();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('grade_student_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_transfers');
        Schema::dropIfExists('student_documents');
        Schema::dropIfExists('student_notes');
        Schema::dropIfExists('student_attendance_records');
    }
};
