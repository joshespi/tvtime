<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Accounts made before confirmation existed were never asked, so they count
     * as confirmed. Without this they'd all be locked out on deploy.
     */
    public function up(): void
    {
        DB::table('users')->whereNull('email_verified_at')->update(['email_verified_at' => now()]);
    }

    /**
     * Nothing to undo: the previous release ignores the column, and clearing it
     * would lock out people who confirmed for real.
     */
    public function down(): void
    {
        //
    }
};
