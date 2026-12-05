<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-user service entitlement: how many devices they may own, and the
     * window in which those devices may connect. Null validity means unlimited.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('device_limit')->default(150)->after('is_active');
            $table->timestamp('valid_from')->nullable()->after('device_limit');
            $table->timestamp('valid_until')->nullable()->after('valid_from');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['device_limit', 'valid_from', 'valid_until']);
        });
    }
};
