<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The last day, on the user's own calendar, that app:send-alerts handled
        // them. Null means never, which is also what the previous release leaves
        // on users it creates if it's rolled back to.
        Schema::table('users', function (Blueprint $table) {
            $table->date('last_alerted_on')->nullable()->after('push_alerts_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_alerted_on');
        });
    }
};
