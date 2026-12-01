<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            // Pro for free with up to Workspace::NONPROFIT_DISPLAYS displays.
            $table->boolean('is_nonprofit')->default(false)->after('is_manually_billed');
            // Pro given by hand until this moment, without a subscription or a card.
            $table->timestamp('pro_until')->nullable()->after('is_nonprofit');
            // What we agreed with the customer, as a label for admins only: community, pro, enterprise.
            $table->string('plan_label', 20)->nullable()->after('pro_until');
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn(['is_nonprofit', 'pro_until', 'plan_label']);
        });
    }
};
