<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The free plan pauses extra displays instead of giving them a status of their own. The flag
 * tells them apart from displays someone paused by hand: only the first come back with Pro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('displays', function (Blueprint $table) {
            $table->boolean('paused_for_plan')->default(false)->after('status');
        });

        DB::table('displays')->where('status', 'requires_pro')
            ->update(['status' => 'deactivated', 'paused_for_plan' => true]);
    }

    public function down(): void
    {
        DB::table('displays')->where('paused_for_plan', true)->update(['status' => 'requires_pro']);

        Schema::table('displays', function (Blueprint $table) {
            $table->dropColumn('paused_for_plan');
        });
    }
};
