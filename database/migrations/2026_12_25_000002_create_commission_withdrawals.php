<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Older installs may already have the Fboard-style v2_withdrawal table.
        // Upgrade it in place instead of failing on CREATE TABLE and leaving the
        // message/event tables absent.
        if (!Schema::hasTable('v2_withdrawal')) {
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
            });
        } else {
            $legacyIntegerStatus = Schema::hasColumn('v2_withdrawal', 'status')
                && in_array(Schema::getColumnType('v2_withdrawal', 'status'), ['int', 'integer', 'tinyint', 'smallint', 'mediumint', 'bigint'], true);

            if ($legacyIntegerStatus && !Schema::hasColumn('v2_withdrawal', 'legacy_status')) {
                Schema::table('v2_withdrawal', function (Blueprint $table) {
                    $table->renameColumn('status', 'legacy_status');
                });
                Schema::table('v2_withdrawal', function (Blueprint $table) {
                    $table->string('status', 32)->default('pending_review');
                });
                DB::table('v2_withdrawal')->where('legacy_status', 1)->update(['status' => 'paid']);
                DB::table('v2_withdrawal')->where('legacy_status', 2)->update(['status' => 'rejected']);
                DB::table('v2_withdrawal')->whereNotIn('legacy_status', [1, 2])->update(['status' => 'pending_review']);
            } elseif (!Schema::hasColumn('v2_withdrawal', 'status')) {
                Schema::table('v2_withdrawal', function (Blueprint $table) {
                    $table->string('status', 32)->default('pending_review');
                });
            }

            if (Schema::hasColumn('v2_withdrawal', 'legacy_status')) {
                DB::table('v2_withdrawal')->where('legacy_status', 1)->update(['status' => 'paid']);
                DB::table('v2_withdrawal')->where('legacy_status', 2)->update(['status' => 'rejected']);
                DB::table('v2_withdrawal')->whereNotIn('legacy_status', [1, 2])->update(['status' => 'pending_review']);
            }

            $columns = [
                'idempotency_key' => fn (Blueprint $table) => $table->string('idempotency_key', 100)->nullable(),
                'review_operator_id' => fn (Blueprint $table) => $table->unsignedInteger('review_operator_id')->nullable(),
                'reviewed_at' => fn (Blueprint $table) => $table->unsignedInteger('reviewed_at')->nullable(),
                'review_remark' => fn (Blueprint $table) => $table->text('review_remark')->nullable(),
                'payment_operator_id' => fn (Blueprint $table) => $table->unsignedInteger('payment_operator_id')->nullable(),
                'paid_at' => fn (Blueprint $table) => $table->unsignedInteger('paid_at')->nullable(),
                'payment_reference' => fn (Blueprint $table) => $table->string('payment_reference', 191)->nullable(),
                'payment_remark' => fn (Blueprint $table) => $table->text('payment_remark')->nullable(),
            ];
            foreach ($columns as $name => $addColumn) {
                if (!Schema::hasColumn('v2_withdrawal', $name)) {
                    Schema::table('v2_withdrawal', $addColumn);
                }
            }

            // Preserve old audit fields while copying them into the new review view.
            if (Schema::hasColumn('v2_withdrawal', 'operator_id')) {
                DB::table('v2_withdrawal')->whereNull('review_operator_id')->update([
                    'review_operator_id' => DB::raw('operator_id'),
                ]);
                DB::table('v2_withdrawal')->where('status', 'paid')->whereNull('payment_operator_id')->update([
                    'payment_operator_id' => DB::raw('operator_id'),
                ]);
            }
            if (Schema::hasColumn('v2_withdrawal', 'remark')) {
                DB::table('v2_withdrawal')->whereNull('review_remark')->update([
                    'review_remark' => DB::raw('remark'),
                ]);
            }
        }

        if (Schema::hasTable('v2_withdrawal') && Schema::hasColumn('v2_withdrawal', 'user_id') && Schema::hasColumn('v2_withdrawal', 'idempotency_key')) {
            $hasUniqueKey = collect(Schema::getIndexes('v2_withdrawal'))->contains(
                fn (array $index) => ($index['unique'] ?? false)
                    && ($index['columns'] ?? []) === ['user_id', 'idempotency_key']
            );
            if (!$hasUniqueKey) {
                Schema::table('v2_withdrawal', function (Blueprint $table) {
                    $table->unique(['user_id', 'idempotency_key'], 'v2_withdrawal_idempotency_unique');
                });
            }
            $hasStatusIndex = collect(Schema::getIndexes('v2_withdrawal'))->contains(
                fn (array $index) => ($index['columns'] ?? []) === ['status']
            );
            if (!$hasStatusIndex) {
                Schema::table('v2_withdrawal', function (Blueprint $table) {
                    $table->index('status', 'v2_withdrawal_status_idx');
                });
            }
        }

        if (!Schema::hasTable('v2_withdrawal_message')) {
            Schema::create('v2_withdrawal_message', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('withdrawal_id')->index();
                $table->unsignedInteger('user_id')->nullable();
                $table->string('sender_type', 16)->default('user');
                $table->text('message');
                $table->unsignedInteger('created_at');
            });
        }

        if (!Schema::hasTable('v2_withdrawal_event')) {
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
    }

    public function down(): void
    {
        // This migration upgrades tables that may contain live legacy records.
        // It is intentionally non-destructive and cannot be safely rolled back.
    }
};
