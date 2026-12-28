<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('institutions', 'verification_status')) {
            Schema::table('institutions', function (Blueprint $table) {
                $table->string('verification_status', 32)->default('unverified')->after('is_verified');
                $table->index('verification_status');
            });

            DB::table('institutions')
                ->where('is_verified', true)
                ->update(['verification_status' => 'verified']);

            DB::table('institutions')
                ->where('is_verified', false)
                ->update(['verification_status' => 'unverified']);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('institutions', 'verification_status')) {
            Schema::table('institutions', function (Blueprint $table) {
                $table->dropIndex(['verification_status']);
                $table->dropColumn('verification_status');
            });
        }
    }
};
