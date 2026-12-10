<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What an activity log entry shows when opened, beyond its one-line summary:
//   details    — the facts of the action (province, year, from/to, the figures
//                changed, a note), see ActivityLogHelper
//   ip_address, user_agent, route — where it was done from (super admin only)
// Entries written before this keep only their summary.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->json('details')->nullable()->after('description');
            $table->string('ip_address', 45)->nullable()->after('details');
            $table->string('user_agent', 512)->nullable()->after('ip_address');
            $table->string('route', 255)->nullable()->after('user_agent');
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropColumn(['details', 'ip_address', 'user_agent', 'route']);
        });
    }
};
