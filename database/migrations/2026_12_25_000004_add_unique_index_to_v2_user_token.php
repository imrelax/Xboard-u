<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_user') || Schema::hasIndex('v2_user', 'v2_user_token_unique')) {
            return;
        }

        $duplicates = DB::table('v2_user')
            ->select('token')
            ->selectRaw('COUNT(*) AS repeats')
            ->groupBy('token')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            $sample = $duplicates->take(5)->map(fn ($row) => trim((string) $row->token) . '(x' . $row->repeats . ')')->implode(', ');
            throw new RuntimeException(
                "Cannot create unique index v2_user_token_unique: {$duplicates->count()} duplicated token(s) found (e.g. {$sample})."
            );
        }

        Schema::table('v2_user', function (Blueprint $table) {
            $table->unique(['token'], 'v2_user_token_unique');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('v2_user') && Schema::hasIndex('v2_user', 'v2_user_token_unique')) {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->dropUnique('v2_user_token_unique');
            });
        }
    }
};