<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_order', function (Blueprint $table) {
            $table->json('fulfillment_snapshot')->nullable();
        });
        Schema::create('v2_order_refunds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->string('method', 16);
            $table->string('state', 24);
            $table->unsignedBigInteger('balance_amount');
            $table->unsignedBigInteger('channel_amount');
            $table->string('reason', 500);
            $table->string('resolution', 500)->nullable();
            $table->json('restored_entitlement')->nullable();
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->string('channel_reference', 128)->nullable()->unique();
            $table->unsignedBigInteger('refunded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_order_refunds');
        Schema::table('v2_order', fn (Blueprint $table) => $table->dropColumn('fulfillment_snapshot'));
    }
};
