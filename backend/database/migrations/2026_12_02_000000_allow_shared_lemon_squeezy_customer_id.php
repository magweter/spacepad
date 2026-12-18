<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let one Lemon Squeezy customer back more than one billable.
 *
 * Lemon Squeezy keeps one customer per e-mail address per store, but billing lives on the
 * workspace. Someone paying for a second workspace, or still carrying a user-addressed
 * customer row from before billing moved, arrives with a customer id that is already on
 * another row. The vendor webhook inserts a customer row for the billable before it writes
 * the order or the subscription, so the unique index made the whole webhook fail and the
 * workspace never got its subscription.
 *
 * Nothing looks customers up by lemon_squeezy_id (the package goes through the billable), so
 * a plain index is all that is needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A self-hosted instance runs without the lemon_squeezy_* tables.
        if (! Schema::hasTable('lemon_squeezy_customers')) {
            return;
        }

        Schema::table('lemon_squeezy_customers', function (Blueprint $table) {
            $table->dropUnique('lemon_squeezy_customers_lemon_squeezy_id_unique');
            $table->index('lemon_squeezy_id');
        });
    }

    /**
     * Fails once two rows share a customer id, which is the point: restoring the unique index
     * would bring back the broken webhook.
     */
    public function down(): void
    {
        if (! Schema::hasTable('lemon_squeezy_customers')) {
            return;
        }

        Schema::table('lemon_squeezy_customers', function (Blueprint $table) {
            $table->dropIndex('lemon_squeezy_customers_lemon_squeezy_id_index');
            $table->unique('lemon_squeezy_id');
        });
    }
};
