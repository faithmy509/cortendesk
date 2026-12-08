<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-user cap on simultaneous live remote-control sessions.
     *
     * Null means "use the installation default" (ourdesk.max_active_sessions,
     * 5 out of the box); 0 means this account is not capped. Keeping the
     * effective value on the user row lets an operator give different buyers
     * different limits without touching server configuration.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('max_sessions')->nullable()->after('device_limit');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('max_sessions');
        });
    }
};
