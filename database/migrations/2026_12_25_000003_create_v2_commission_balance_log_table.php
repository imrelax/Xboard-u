<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('v2_commission_balance_log')) return;

        Schema::create('v2_commission_balance_log', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('user_id');
            $table->bigInteger('amount')->comment('变动金额，分，正数增加，负数扣减');
            $table->bigInteger('balance_after')->comment('变动后佣金余额，分');
            $table->string('type', 32);
            $table->string('reference', 191)->nullable();
            $table->string('description', 500)->nullable();
            $table->integer('created_at');

            $table->index(['user_id', 'id'], 'commission_balance_log_user_id');
            $table->index(['type', 'id'], 'commission_balance_log_type');
            $table->index(['created_at', 'id'], 'commission_balance_log_created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_commission_balance_log');
    }
};
