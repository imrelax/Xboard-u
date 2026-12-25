<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v2_withdrawal', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->index();
            $table->unsignedInteger('amount')->comment('申请金额，单位分');
            $table->string('withdraw_method', 100);
            $table->string('withdraw_account', 255);
            $table->string('status', 32)->default('pending_review')->index();
            $table->string('idempotency_key', 100)->nullable();
            $table->unsignedInteger('review_operator_id')->nullable();
            $table->unsignedInteger('reviewed_at')->nullable();
            $table->text('review_remark')->nullable();
            $table->unsignedInteger('payment_operator_id')->nullable();
            $table->unsignedInteger('paid_at')->nullable();
            $table->string('payment_reference', 191)->nullable();
            $table->text('payment_remark')->nullable();
            $table->unsignedInteger('created_at');
            $table->unsignedInteger('updated_at');
            $table->unique(['user_id', 'idempotency_key'], 'v2_withdrawal_idempotency_unique');
            $table->index(['status', 'created_at'], 'v2_withdrawal_status_created_idx');
            $table->index(['user_id', 'created_at'], 'v2_withdrawal_user_created_idx');
        });

        Schema::create('v2_withdrawal_message', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('withdrawal_id')->index();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('sender_type', 16)->default('user');
            $table->text('message');
            $table->unsignedInteger('created_at');
        });

        Schema::create('v2_withdrawal_event', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('withdrawal_id')->index();
            $table->string('type', 40);
            $table->string('status', 32);
            $table->string('title', 120);
            $table->text('description')->nullable();
            $table->string('actor_type', 16)->default('system');
            $table->unsignedInteger('actor_id')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedInteger('created_at');
            $table->index(['withdrawal_id', 'created_at'], 'v2_withdrawal_event_timeline_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_withdrawal_event');
        Schema::dropIfExists('v2_withdrawal_message');
        Schema::dropIfExists('v2_withdrawal');
    }
};
