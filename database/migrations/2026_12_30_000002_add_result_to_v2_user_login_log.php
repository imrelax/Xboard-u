<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_user_login_log', function (Blueprint $table) {
            $table->string('result', 16)->default('success');
            $table->string('failure_reason', 32)->nullable();
            $table->index(['result', 'login_at'], 'v2_login_log_result_time_idx');
        });
    }

    public function down(): void
    {
        DB::table('v2_user_login_log')->where('result', 'failed')->delete();
        Schema::table('v2_user_login_log', function (Blueprint $table) {
            $table->dropIndex('v2_login_log_result_time_idx');
            $table->dropColumn(['result', 'failure_reason']);
        });
    }
};
