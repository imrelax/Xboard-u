<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LoginLogTableMigrationTest extends TestCase
{
    private function migration(): object
    {
        return require database_path('migrations/2026_12_26_000001_create_v2_user_login_log_table.php');
    }

    private function withIsolatedConnection(callable $callback): void
    {
        $previous = DB::getDefaultConnection();
        config(['database.connections.login_log_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::setDefaultConnection('login_log_fixture');
        try {
            $callback();
        } finally {
            DB::setDefaultConnection($previous);
            DB::purge('login_log_fixture');
        }
    }

    public function test_legacy_login_log_table_is_renamed_and_replaced_by_the_new_schema(): void
    {
        $this->withIsolatedConnection(function () {
            Schema::create('v2_user_login_log', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->integer('user_id');
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->string('method', 32)->nullable();
                $table->timestamps();
            });
            DB::table('v2_user_login_log')->insert([
                'user_id' => 9,
                'ip' => '203.0.113.7',
                'user_agent' => 'legacy-agent',
                'method' => 'password',
                'created_at' => '2026-12-19 20:02:22',
                'updated_at' => '2026-12-19 20:02:22',
            ]);

            $migration = $this->migration();
            $migration->up();

            $this->assertTrue(Schema::hasTable('v2_user_login_log'));
            $this->assertTrue(Schema::hasTable('v2_user_login_log_legacy'));
            foreach (['login_method', 'client_type', 'app_name', 'app_version', 'ip', 'user_agent', 'login_at'] as $column) {
                $this->assertTrue(Schema::hasColumn('v2_user_login_log', $column), "missing column {$column}");
            }
            $this->assertFalse(Schema::hasColumn('v2_user_login_log', 'method'));
            $this->assertFalse(Schema::hasColumn('v2_user_login_log', 'created_at'));

            $legacy = DB::table('v2_user_login_log_legacy')->where('user_id', 9)->first();
            $this->assertNotNull($legacy);
            $this->assertSame('legacy-agent', $legacy->user_agent);
            $this->assertSame('password', $legacy->method);

            DB::table('v2_user_login_log')->insert([
                'user_id' => 9,
                'login_method' => 'password',
                'client_type' => 'web',
                'login_at' => time(),
            ]);
            $this->assertSame(1, DB::table('v2_user_login_log')->count());

            $migration->up();
            $this->assertSame(1, DB::table('v2_user_login_log_legacy')->count());
            $this->assertSame(1, DB::table('v2_user_login_log')->count());
        });
    }

    public function test_fresh_install_creates_the_table_with_its_indexes(): void
    {
        $this->withIsolatedConnection(function () {
            $migration = $this->migration();
            $migration->up();

            $this->assertTrue(Schema::hasTable('v2_user_login_log'));
            $this->assertFalse(Schema::hasTable('v2_user_login_log_legacy'));
            foreach (['login_method', 'client_type', 'app_name', 'app_version', 'ip', 'user_agent', 'login_at'] as $column) {
                $this->assertTrue(Schema::hasColumn('v2_user_login_log', $column), "missing column {$column}");
            }

            $indexes = array_column(DB::select("PRAGMA index_list('v2_user_login_log')"), 'name');
            foreach ([
                'v2_login_log_user_time_idx',
                'v2_login_log_time_idx',
                'v2_login_log_client_time_idx',
                'v2_login_log_method_time_idx',
            ] as $index) {
                $this->assertContains($index, $indexes, "missing index {$index}");
            }

            $migration->up();
            $this->assertTrue(Schema::hasTable('v2_user_login_log'));
            $this->assertFalse(Schema::hasTable('v2_user_login_log_legacy'));
        });
    }
}
