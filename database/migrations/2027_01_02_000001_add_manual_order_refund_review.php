<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $needsEntitlement = !Schema::hasColumn('v2_order_refunds', 'restored_entitlement');
        $needsResolution = !Schema::hasColumn('v2_order_refunds', 'resolution');
        Schema::table('v2_order_refunds', function (Blueprint $table) use ($needsEntitlement, $needsResolution) {
            $table->json('manual_review')->nullable();
            if ($needsEntitlement) {
                $table->json('restored_entitlement')->nullable();
            }
            if ($needsResolution) {
                $table->string('resolution', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('v2_order_refunds', fn (Blueprint $table) => $table->dropColumn('manual_review'));
    }
};
