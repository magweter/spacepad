<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The scopes an account signed in with, so a token refresh asks for the same ones. Personal
 * Microsoft accounts sign in with their own calendar scopes; null means the default work scopes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlook_accounts', function (Blueprint $table) {
            $table->string('oauth_scopes')->nullable()->after('permission_type');
        });
    }

    public function down(): void
    {
        Schema::table('outlook_accounts', function (Blueprint $table) {
            $table->dropColumn('oauth_scopes');
        });
    }
};
