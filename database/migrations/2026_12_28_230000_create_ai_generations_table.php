<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive migration for AI Teacher Assistant generations, approvals, and usage logging.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->nullable()->constrained()->nullOnDelete();
            // lesson_prep | assessment | educational_content | student_analysis
            $table->string('feature', 40);
            $table->string('provider', 30);
            $table->string('model', 80);
            $table->string('language', 10)->default('ar');
            $table->json('input_params');
            $table->json('generated_content')->nullable();
            $table->json('edited_content')->nullable();
            // draft | approved | discarded | failed
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'feature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_generations');
    }
};
