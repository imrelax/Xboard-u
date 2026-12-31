<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('v2_order', 'completed_at')) {
            Schema::table('v2_order', function (Blueprint $table): void {
                $table->bigInteger('completed_at')->nullable();
            });
        }

        // Only recover timestamps recorded by the previous provisioning path.
        // paid_at and updated_at cannot prove when an order was opened.
        DB::table('v2_order')
            ->whereIn('status', [3, 4])
            ->whereNull('completed_at')
            ->where('service_opened_at', '>', 0)
            ->where('service_opened_at', '<=', time())
            ->whereColumn('service_opened_at', '>=', 'created_at')
            ->where(function ($query): void {
                $query->whereNull('paid_at')
                    ->orWhere('paid_at', '<=', 0)
                    ->orWhereColumn('service_opened_at', '>=', 'paid_at');
            })
            ->update(['completed_at' => DB::raw('service_opened_at')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_order', 'completed_at')) {
            Schema::table('v2_order', function (Blueprint $table): void {
                $table->dropColumn('completed_at');
            });
        }
    }
};
