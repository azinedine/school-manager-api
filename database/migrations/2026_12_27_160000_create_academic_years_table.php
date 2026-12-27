<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive migration: creates the academic_years table.
 *
 * Rollback: drops only the new table (nothing pre-existing is touched).
 * Note: roll back the later migrations that reference this table first
 * (`php artisan migrate:rollback --step=4` from the latest batch).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_years', function (Blueprint $table) {
            $table->id();
            // restrictOnDelete: an institution holding academic years can never be hard-deleted by accident.
            $table->foreignId('institution_id')->constrained()->restrictOnDelete();
            $table->string('name', 20); // e.g. 2026/2027
            $table->date('start_date');
            $table->date('end_date');
            // draft | active | closed | archived
            $table->string('status', 20)->default('draft');
            // Equals institution_id while status = 'active', NULL otherwise.
            // The UNIQUE index guarantees at most one active year per institution
            // (portable replacement for a partial unique index on MySQL/SQLite).
            $table->unsignedBigInteger('active_institution_id')->nullable()->unique();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['institution_id', 'name']);
            $table->index(['institution_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_years');
    }
};
