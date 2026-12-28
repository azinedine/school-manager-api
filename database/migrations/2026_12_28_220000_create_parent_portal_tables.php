<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive migration for the Parent Portal:
 *  - parent_student_links: explicit admin-managed links between parent users and grade_students
 *  - institutions.allow_parent_messaging: institution policy toggle
 *  - announcements: institution announcements for parents/teachers/all
 *  - parent_messages: parent <-> institution/teacher messaging
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->boolean('allow_parent_messaging')->default(true)->after('is_active');
        });

        Schema::create('parent_student_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('grade_student_id')->constrained('grade_students')->cascadeOnDelete();
            $table->string('relationship', 20)->default('guardian'); // father | mother | guardian | other
            $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['parent_id', 'grade_student_id'], 'unique_parent_student');
            $table->index('parent_id');
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->text('body');
            $table->string('audience', 20)->default('parents'); // all | parents | teachers
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['institution_id', 'audience']);
        });

        Schema::create('parent_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('grade_student_id')->nullable()->constrained('grade_students')->nullOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->string('subject');
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['parent_id', 'created_at']);
            $table->index(['institution_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parent_messages');
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('parent_student_links');

        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn('allow_parent_messaging');
        });
    }
};
