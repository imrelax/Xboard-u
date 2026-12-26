<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Older deployments shipped an unrelated v2_user_login_log table (id, user_id, ip,
        // user_agent, method, timestamps) with no code left referencing it, so keep its rows
        // under a legacy name instead of letting it block the new schema.
        if (Schema::hasTable('v2_user_login_log')) {
            if (Schema::hasColumn('v2_user_login_log', 'login_at')) {
                return;
            }
            $legacy = 'v2_user_login_log_legacy';
            if (Schema::hasTable($legacy)) {
                $legacy .= '_' . date('YmdHis');
            }
            Schema::rename('v2_user_login_log', $legacy);
        }

        Schema::create('v2_user_login_log', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('user_id');
            $table->string('login_method', 32);
            $table->string('client_type', 16)->default('web');
            $table->string('app_name', 100)->nullable();
            $table->string('app_version', 50)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 1000)->nullable();
            $table->unsignedInteger('login_at');
            $table->index(['user_id', 'login_at'], 'v2_login_log_user_time_idx');
            $table->index('login_at', 'v2_login_log_time_idx');
            $table->index(['client_type', 'login_at'], 'v2_login_log_client_time_idx');
            $table->index(['login_method', 'login_at'], 'v2_login_log_method_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_user_login_log');
    }
};
