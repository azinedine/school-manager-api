<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('municipalities', 'code')) {
            Schema::table('municipalities', function (Blueprint $table) {
                $table->string('code', 10)->nullable()->after('wilaya_id');
                $table->index('code');
            });
        }

        if (! Schema::hasColumn('institutions', 'is_verified')) {
            Schema::table('institutions', function (Blueprint $table) {
                $table->boolean('is_verified')->default(true)->after('is_active');
            });
        }

        if (! Schema::hasColumn('institutions', 'verification_notes')) {
            Schema::table('institutions', function (Blueprint $table) {
                $table->string('verification_notes', 500)->nullable()->after('is_verified');
            });
        }

        // Normalize legacy 'high' institution type to 'secondary' without deleting records
        DB::table('institutions')
            ->where('type', 'high')
            ->update(['type' => 'secondary']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('institutions', 'verification_notes')) {
            Schema::table('institutions', function (Blueprint $table) {
                $table->dropColumn('verification_notes');
            });
        }

        if (Schema::hasColumn('institutions', 'is_verified')) {
            Schema::table('institutions', function (Blueprint $table) {
                $table->dropColumn('is_verified');
            });
        }

        if (Schema::hasColumn('municipalities', 'code')) {
            Schema::table('municipalities', function (Blueprint $table) {
                $table->dropIndex(['code']);
                $table->dropColumn('code');
            });
        }
    }
};
