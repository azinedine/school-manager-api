<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            if (! Schema::hasColumn('institutions', 'latitude')) {
                $table->decimal('latitude', 10, 7)->nullable()->after('address');
            }
            if (! Schema::hasColumn('institutions', 'longitude')) {
                $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            }
            if (! Schema::hasColumn('institutions', 'source')) {
                $table->string('source', 100)->nullable()->after('longitude');
            }
            if (! Schema::hasColumn('institutions', 'source_reference')) {
                $table->string('source_reference', 255)->nullable()->after('source');
            }
        });

        // Add indexes if not already present
        $this->addIndexSafely('institutions', 'wilaya_id', 'institutions_wilaya_id_idx');
        $this->addIndexSafely('institutions', 'municipality_id', 'institutions_municipality_id_idx');
        $this->addIndexSafely('institutions', 'type', 'institutions_type_idx');
        $this->addIndexSafely('institutions', 'code', 'institutions_code_idx');
        $this->addIndexSafely('institutions', 'source_reference', 'institutions_source_ref_idx');

        if (! Schema::hasTable('institution_import_logs')) {
            Schema::create('institution_import_logs', function (Blueprint $table) {
                $table->id();
                $table->string('source', 100);
                $table->string('source_url', 255)->nullable();
                $table->unsignedInteger('total_records')->default(0);
                $table->unsignedInteger('middle_count')->default(0);
                $table->unsignedInteger('secondary_count')->default(0);
                $table->unsignedInteger('created_count')->default(0);
                $table->unsignedInteger('updated_count')->default(0);
                $table->unsignedInteger('skipped_count')->default(0);
                $table->unsignedInteger('duplicate_count')->default(0);
                $table->unsignedInteger('unmatched_count')->default(0);
                $table->json('unmatched_samples')->nullable();
                $table->json('errors')->nullable();
                $table->timestamp('synced_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('institution_audits')) {
            Schema::create('institution_audits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('institution_id')->constrained('institutions')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 50);
                $table->json('changes')->nullable();
                $table->timestamps();

                $table->index(['institution_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('institution_audits');
        Schema::dropIfExists('institution_import_logs');

        Schema::table('institutions', function (Blueprint $table) {
            foreach (['source_reference', 'source', 'longitude', 'latitude'] as $col) {
                if (Schema::hasColumn('institutions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    private function addIndexSafely(string $table, string $column, string $indexName): void
    {
        try {
            Schema::table($table, function (Blueprint $blueprint) use ($column, $indexName) {
                $blueprint->index($column, $indexName);
            });
        } catch (\Throwable) {
            // Index already exists
        }
    }
};
