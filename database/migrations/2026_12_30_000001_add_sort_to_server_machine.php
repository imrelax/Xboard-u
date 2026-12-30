<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->integer('sort')->nullable()->index()->after('id');
        });

        $order = 1;
        foreach (DB::table('v2_server_machine')->orderBy('id')->pluck('id') as $id) {
            DB::table('v2_server_machine')->where('id', $id)->update(['sort' => $order++]);
        }
    }

    public function down(): void
    {
        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->dropIndex(['sort']);
            $table->dropColumn('sort');
        });
    }
};
