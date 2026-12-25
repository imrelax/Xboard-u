<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_user_balance_log', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('user_id');
            $table->bigInteger('amount');
            $table->bigInteger('balance_after');
            $table->string('order_no', 64)->nullable();
            $table->string('type', 32);
            $table->string('source_ip', 45)->nullable();
            $table->string('source_location', 191)->nullable();
            $table->text('user_agent')->nullable();
            $table->integer('created_at');

            $table->index(['user_id', 'id'], 'user_balance_log_user_id');
            $table->index(['created_at', 'id'], 'user_balance_log_created_at');
            $table->index(['type', 'id'], 'user_balance_log_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_user_balance_log');
    }
};
