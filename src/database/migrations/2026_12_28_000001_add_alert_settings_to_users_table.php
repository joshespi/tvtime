<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Defaulted, so the previous release can still create users if it's
        // rolled back to, and existing users keep getting alerts.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('email_alerts_enabled')->default(true)->after('recommendations_enabled');
            $table->boolean('push_alerts_enabled')->default(true)->after('email_alerts_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['email_alerts_enabled', 'push_alerts_enabled']);
        });
    }
};
