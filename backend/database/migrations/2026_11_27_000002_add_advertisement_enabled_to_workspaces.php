<?php

use App\Models\DisplayProfileSetting;
use App\Models\DisplaySetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Advertisement becomes a workspace feature, switched on by an admin per workspace, instead of a
 * flag on a user that showed it in every workspace that user opened.
 *
 * Workspaces that already run advertisements keep them: a member has the old user flag and one of
 * its displays or profiles has advertisement switched on or an advertisement image.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->boolean('advertisement_enabled')->default(false)->after('is_manually_billed');
        });

        $flagged = DB::table('user_feature_flags')->where('advertisement', true)->pluck('user_id');
        if ($flagged->isEmpty()) {
            return;
        }

        $workspaces = DB::table('workspace_members')->whereIn('user_id', $flagged)->distinct()->pluck('workspace_id');

        foreach ($workspaces as $workspaceId) {
            $displayIds = DB::table('displays')->where('workspace_id', $workspaceId)->pluck('id');
            $profileIds = DB::table('display_profiles')->where('workspace_id', $workspaceId)->pluck('id');

            // Values are encrypted, so they are read through the models.
            $inUse = fn ($settings) => $settings->contains(fn ($s) => $s->key === 'advertisement_image'
                ? filled($s->value)
                : filter_var($s->value, FILTER_VALIDATE_BOOLEAN));

            $uses = $inUse(DisplaySetting::whereIn('display_id', $displayIds)->whereIn('key', ['advertisement_enabled', 'advertisement_image'])->get())
                || $inUse(DisplayProfileSetting::whereIn('display_profile_id', $profileIds)->whereIn('key', ['advertisement_enabled', 'advertisement_image'])->get());

            if ($uses) {
                DB::table('workspaces')->where('id', $workspaceId)->update(['advertisement_enabled' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn('advertisement_enabled');
        });
    }
};
