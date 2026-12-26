<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('v2_user_login_log')) {
            return;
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
