<?php

namespace Tests\Feature\Admin;

use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Plugin\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderModuleAuditTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::withoutEvents(fn () => User::forceCreate($attributes + [
            'email' => Str::random(10).'@example.test',
            'password' => 'unused',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
            'balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
        ]));
    }

    private function root(): string
    {
        Sanctum::actingAs($this->user(['is_admin' => true]));
        return '/api/v2/'.hash('crc32b', config('app.key')).'/order';
    }

    private function plan(array $attributes = []): Plan
    {
        return $this->createSalePlan($attributes + [
            'name' => 'audit',
            'group_id' => 1,
            'transfer_enable' => 100,
            'prices' => ['monthly' => 10, 'reset_traffic' => 3],
            'show' => true,
            'sell' => true,
            'renew' => true,
        ]);
    }

    private function order(User $user, Plan $plan, array $attributes = []): Order
    {
        return Order::create($attributes + [
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => uniqid('audit_', true),
            'total_amount' => 500,
            'balance_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_admin_period_filter_accepts_legacy_and_current_period_keys(): void
    {
        $root = $this->root();
        $buyer = $this->user();
        $plan = $this->plan();
        $monthly = $this->order($buyer, $plan, ['period' => Plan::PERIOD_MONTHLY]);
        $quarterly = $this->order($buyer, $plan, ['period' => Plan::PERIOD_QUARTERLY]);

        foreach (['month_price', 'monthly', 'eq:month_price', 'eq:monthly'] as $value) {
            $this->postJson($root.'/fetch', ['filter' => [['id' => 'period', 'value' => $value]]])
                ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $monthly->id);
        }
        $this->postJson($root.'/fetch', ['filter' => [['id' => 'period', 'value' => 'quarter_price']]])
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $quarterly->id);
        $this->postJson($root.'/fetch', ['filter' => [['id' => 'period', 'value' => ['month_price', 'quarter_price']]]])
            ->assertOk()->assertJsonPath('total', 2);
        $this->postJson($root.'/fetch', ['filter' => [['id' => 'period', 'value' => ['monthly', 'quarterly']]]])
            ->assertOk()->assertJsonPath('total', 2);
    }

    public function test_order_endpoints_reject_non_scalar_ids_and_coupon_code(): void
    {
        $root = $this->root();
        $buyer = $this->user();
        $plan = $this->plan();
        $order = $this->order($buyer, $plan);

        foreach (['detail', 'paid', 'cancel', 'update', 'retry'] as $action) {
            $this->postJson($root.'/'.$action, ['trade_no' => [$order->trade_no], 'id' => [$order->id]])
                ->assertStatus(400)->assertJsonPath('message', '订单不存在');
        }
        $this->postJson($root.'/detail', ['id' => 'not-a-number'])
            ->assertStatus(400)->assertJsonPath('message', '订单不存在');
        $this->postJson($root.'/detail', ['id' => $order->id])->assertOk()
            ->assertJsonPath('data.id', $order->id);

        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/user/order/save', ['plan_id' => $plan->id, 'period' => 'month_price',
            'coupon_code' => ['bad']])->assertUnprocessable();
        Sanctum::actingAs($this->user());
        $this->postJson('/api/v1/user/order/save', ['plan_id' => $plan->id, 'period' => 'month_price',
            'coupon_code' => ''])->assertOk();
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => [$order->trade_no]])->assertUnprocessable();
        $this->getJson('/api/v1/user/order/check?'.http_build_query(['trade_no' => [$order->trade_no]]))
            ->assertStatus(400)->assertJsonPath('message', __('Order does not exist'));
        $this->postJson('/api/v1/user/order/cancel', ['trade_no' => [$order->trade_no]])
            ->assertStatus(422)->assertJsonPath('message', __('Invalid parameter'));
        $this->getJson('/api/v1/user/order/fetch?status=4')->assertOk();
        $this->getJson('/api/v1/user/order/fetch?status=7')->assertUnprocessable();
    }

    public function test_user_order_status_filter_returns_discounted_orders(): void
    {
        $buyer = $this->user();
        $plan = $this->plan();
        $discounted = $this->order($buyer, $plan, ['status' => Order::STATUS_DISCOUNTED]);
        $this->order($buyer, $plan, ['status' => Order::STATUS_COMPLETED]);
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/user/order/fetch?status=4')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $discounted->id);
    }

    public function test_admin_update_rejects_status_and_commission_approval_still_works(): void
    {
        $root = $this->root();
        $buyer = $this->user();
        $order = $this->order($buyer, $this->plan(), ['status' => Order::STATUS_PENDING]);

        foreach ([Order::STATUS_COMPLETED, Order::STATUS_PROCESSING] as $status) {
            $this->postJson($root.'/update', ['trade_no' => $order->trade_no, 'status' => $status])
                ->assertStatus(422)->assertJsonPath('message', '订单状态不支持直接修改');
        }
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);

        $order->update(['status' => Order::STATUS_COMPLETED]);
        $this->postJson($root.'/update', ['trade_no' => $order->trade_no, 'commission_status' => 1])
            ->assertOk()->assertJsonPath('data', true);
        $this->assertSame(1, (int) $order->fresh()->commission_status);
    }

    public function test_assign_validates_reset_eligibility_and_plan_id_type(): void
    {
        $root = $this->root();
        $plan = $this->plan();
        $other = $this->plan(['name' => 'other']);
        $active = $this->user(['plan_id' => $plan->id, 'expired_at' => time() + 86400, 'transfer_enable' => 1024]);
        $expired = $this->user(['plan_id' => $plan->id, 'expired_at' => time() - 60, 'transfer_enable' => 1024]);
        $foreign = $this->user(['plan_id' => $other->id, 'expired_at' => time() + 86400, 'transfer_enable' => 1024]);

        $this->postJson($root.'/assign', ['email' => $active->email, 'plan_id' => [$plan->id],
            'period' => 'month_price', 'total_amount' => 0])->assertUnprocessable();
        foreach ([$expired, $foreign] as $ineligible) {
            $this->postJson($root.'/assign', ['email' => $ineligible->email, 'plan_id' => $plan->id,
                'period' => 'reset_price', 'total_amount' => 0])->assertStatus(400)
                ->assertJsonPath('message', '该用户当前不符合该订阅的流量重置条件');
        }
        $this->assertSame(0, Order::where('period', Plan::PERIOD_RESET_TRAFFIC)->count());

        $this->postJson($root.'/assign', ['email' => $active->email, 'plan_id' => $plan->id,
            'period' => 'reset_price', 'total_amount' => 0])->assertOk();
        $this->assertSame(Order::TYPE_RESET_TRAFFIC,
            (int) Order::where('user_id', $active->id)->firstOrFail()->type);
    }

    public function test_paid_and_zero_amount_checkout_succeed_when_provisioning_fails(): void
    {
        $plan = $this->plan();
        $paidUser = $this->user();
        $paidOrder = $this->order($paidUser, $plan);
        $zeroUser = $this->user();
        $zeroOrder = $this->order($zeroUser, $plan, ['total_amount' => 0]);

        HookManager::register('order.open.before', static function (): void {
            throw new \RuntimeException('fixture provisioning failure');
        });
        try {
            $this->assertTrue((new OrderService($paidOrder))->paid('gateway-failure'));
            $this->assertSame(Order::STATUS_PROCESSING, (int) $paidOrder->fresh()->status);
            $this->assertNull($paidOrder->fresh()->completed_at);
            $this->assertSame('gateway-failure', $paidOrder->fresh()->callback_no);
            $this->assertNull($paidUser->fresh()->plan_id);

            Sanctum::actingAs($zeroUser);
            $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $zeroOrder->trade_no])
                ->assertOk()->assertJson(['type' => -1, 'data' => true]);
            $this->assertSame(Order::STATUS_PROCESSING, (int) $zeroOrder->fresh()->status);
            $this->assertNull($zeroOrder->fresh()->completed_at);
            $this->assertNull($zeroUser->fresh()->plan_id);
        } finally {
            HookManager::remove('order.open.before');
        }

        (new OrderService($paidOrder->fresh()))->open();
        $this->assertSame(Order::STATUS_COMPLETED, (int) $paidOrder->fresh()->status);
        $this->assertNotNull($paidOrder->fresh()->completed_at);
        $this->assertSame($plan->id, $paidUser->fresh()->plan_id);
    }

    public function test_completion_time_is_admin_only_and_survives_commission_updates_and_retries(): void
    {
        $root = $this->root();
        $buyer = $this->user();
        $order = $this->order($buyer, $this->plan(), [
            'created_at' => time() - 300,
            'paid_at' => time() - 200,
            'status' => Order::STATUS_PROCESSING,
        ]);

        $this->postJson($root.'/detail', ['id' => $order->id])->assertOk()
            ->assertJsonPath('data.completed_at', null);

        $before = time();
        (new OrderService($order))->open();
        $completed = $order->fresh();
        $this->assertSame(Order::STATUS_COMPLETED, $completed->status);
        $this->assertGreaterThanOrEqual($before, $completed->completed_at);
        $this->assertLessThanOrEqual(time(), $completed->completed_at);

        // Use a past completion time to detect unintended rewrites even in the same second.
        $completedAt = time() - 100;
        $completed->update(['completed_at' => $completedAt]);
        (new OrderService($completed->fresh()))->open();
        $this->postJson($root.'/update', ['trade_no' => $order->trade_no, 'commission_status' => 1])
            ->assertOk();
        $this->assertSame($completedAt, $order->fresh()->completed_at);

        $this->postJson($root.'/detail', ['id' => $order->id])->assertOk()
            ->assertJsonPath('data.completed_at', $completedAt);
        $this->postJson($root.'/fetch', ['filter' => [['id' => 'id', 'value' => [$order->id]]]])
            ->assertOk()->assertJsonPath('data.0.completed_at', $completedAt);

        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/user/order/fetch')->assertOk()
            ->assertJsonMissingPath('data.0.completed_at');
        $this->getJson('/api/v1/user/order/detail?trade_no='.$order->trade_no)->assertOk()
            ->assertJsonMissingPath('data.completed_at');
    }

    public function test_completion_time_migration_only_backfills_reliable_historical_service_dates(): void
    {
        $buyer = $this->user();
        $plan = $this->plan();
        $created = time() - 500;
        $paid = $created + 10;
        $opened = $paid + 10;
        $updated = $opened + 100;
        $fixture = [
            'created_at' => $created, 'paid_at' => $paid, 'updated_at' => $updated,
            'status' => Order::STATUS_COMPLETED, 'service_opened_at' => $opened,
        ];
        $valid = $this->order($buyer, $plan, $fixture);
        $discounted = $this->order($buyer, $plan, ['status' => Order::STATUS_DISCOUNTED] + $fixture);
        $missing = $this->order($buyer, $plan, ['service_opened_at' => null] + $fixture);
        $invalid = $this->order($buyer, $plan, ['service_opened_at' => $paid - 1] + $fixture);
        $future = $this->order($buyer, $plan, ['service_opened_at' => time() + 60] + $fixture);
        $processing = $this->order($buyer, $plan, ['status' => Order::STATUS_PROCESSING] + $fixture);
        $existing = $this->order($buyer, $plan, ['completed_at' => $opened + 1] + $fixture);

        $migration = require database_path('migrations/2026_12_31_000001_add_order_completed_at.php');
        $migration->up();
        $migration->up();

        $this->assertSame($opened, $valid->fresh()->completed_at);
        $this->assertSame($opened, $discounted->fresh()->completed_at);
        $this->assertSame($opened + 1, $existing->fresh()->completed_at);
        $this->assertSame($updated, $valid->fresh()->updated_at);
        foreach ([$missing, $invalid, $future, $processing] as $order) {
            $this->assertNull($order->fresh()->completed_at);
        }
    }

    public function test_check_order_cancels_expired_pending_orders_without_queue(): void
    {
        Queue::fake();
        $plan = $this->plan();
        $buyer = $this->user();
        $expired = $this->order($buyer, $plan, [
            'status' => Order::STATUS_PENDING,
            'balance_amount' => 100,
            'total_amount' => 400,
            'created_at' => time() - 7200 - 60,
        ]);
        $fresh = $this->order($buyer, $plan, ['status' => Order::STATUS_PENDING]);
        $processing = $this->order($this->user(), $plan, ['status' => Order::STATUS_PROCESSING]);

        $this->artisan('check:order')->assertSuccessful();

        $this->assertSame(Order::STATUS_CANCELLED, (int) $expired->fresh()->status);
        $this->assertSame(100, (int) $buyer->fresh()->balance);
        $this->assertSame(Order::STATUS_PENDING, (int) $fresh->fresh()->status);
        $this->assertSame(Order::STATUS_PROCESSING, (int) $processing->fresh()->status);
        Queue::assertPushed(OrderHandleJob::class, 1);
    }

    public function test_admin_retry_handles_invalid_state_capacity_and_failure(): void
    {
        $root = $this->root();
        $pending = $this->order($this->user(), $this->plan());
        $this->postJson($root.'/retry', ['trade_no' => $pending->trade_no])
            ->assertStatus(400)->assertJsonPath('message', '只能对开通中的订单进行操作');

        $fullPlan = $this->plan(['name' => 'full', 'capacity_limit' => 1]);
        $holder = $this->user(['plan_id' => $fullPlan->id, 'expired_at' => time() + 86400]);
        $waiter = $this->order($this->user(), $fullPlan, ['status' => Order::STATUS_PROCESSING, 'total_amount' => 500]);
        $this->postJson($root.'/retry', ['trade_no' => $waiter->trade_no])->assertStatus(409)
            ->assertJsonPath('message', '当前订阅容量不足，订单保持开通中，将在有席位时自动开通');
        $this->assertSame(Order::STATUS_PROCESSING, (int) $waiter->fresh()->status);
        $this->assertSame($holder->id, (int) User::findOrFail($holder->id)->id);

        $openUser = $this->user();
        $order = $this->order($openUser, $this->plan(['name' => 'open']), ['status' => Order::STATUS_PROCESSING]);
        $this->postJson($root.'/retry', ['trade_no' => $order->trade_no])
            ->assertOk()->assertJsonPath('data', true);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $this->assertSame($order->plan_id, (int) $openUser->fresh()->plan_id);

        $failing = $this->order($this->user(), $this->plan(['name' => 'failing']), ['status' => Order::STATUS_PROCESSING]);
        HookManager::register('order.open.before', static function (): void {
            throw new \RuntimeException('fixture provisioning failure');
        });
        try {
            $this->postJson($root.'/retry', ['trade_no' => $failing->trade_no])->assertStatus(500)
                ->assertJsonPath('message', '开通失败，请稍后重试');
            $this->assertSame(Order::STATUS_PROCESSING, (int) $failing->fresh()->status);
        } finally {
            HookManager::remove('order.open.before');
        }
    }

    public function test_retry_identifies_paid_reset_subscription_conflict(): void
    {
        $root = $this->root();
        $plan = $this->plan();
        $buyer = $this->user();
        $order = $this->order($buyer, $plan, [
            'period' => Plan::PERIOD_RESET_TRAFFIC,
            'type' => Order::TYPE_RESET_TRAFFIC,
            'status' => Order::STATUS_PROCESSING,
        ]);

        $this->postJson($root.'/retry', ['trade_no' => $order->trade_no])
            ->assertStatus(409)
            ->assertJsonPath('message', '用户当前订阅已变更或失效，已收款订单保持开通中，请核对订单后处理');
        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->fresh()->status);
    }

    public function test_paid_reset_refund_requires_evidence_and_releases_balance_once(): void
    {
        $root = $this->root();
        $buyer = $this->user();
        $order = $this->order($buyer, $this->plan(), [
            'period' => Plan::PERIOD_RESET_TRAFFIC,
            'type' => Order::TYPE_RESET_TRAFFIC,
            'status' => Order::STATUS_PROCESSING,
            'paid_at' => time(),
            'balance_amount' => 150,
        ]);
        $payload = ['trade_no' => $order->trade_no];
        $this->postJson($root.'/retry', $payload)->assertStatus(409);
        $this->assertNotNull($order->fresh()->reset_conflict_at);
        Queue::fake();
        $this->artisan('check:order')->assertSuccessful();
        Queue::assertNotPushed(OrderHandleJob::class);

        $this->postJson($root.'/confirmResetRefund', $payload)->assertStatus(422);
        $payload['refund_reference'] = 'epay-refund-fixture';
        $this->postJson($root.'/confirmResetRefund', $payload)->assertOk();
        $this->postJson($root.'/confirmResetRefund', $payload)->assertStatus(409);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        $this->assertSame('epay-refund-fixture', $order->fresh()->reset_refund_reference);
        $this->assertSame(150, (int) $buyer->fresh()->balance);
        $this->assertDatabaseHas('v2_user_balance_log', [
            'user_id' => $buyer->id, 'order_no' => $order->trade_no, 'amount' => 150, 'type' => 'refund',
        ]);

        $otherBuyer = $this->user();
        $other = $this->order($otherBuyer, $this->plan(), [
            'period' => Plan::PERIOD_RESET_TRAFFIC,
            'type' => Order::TYPE_RESET_TRAFFIC,
            'status' => Order::STATUS_PROCESSING,
            'paid_at' => time(),
            'reset_conflict_at' => time(),
            'balance_amount' => 200,
        ]);
        $this->postJson($root.'/confirmResetRefund', ['trade_no' => $other->trade_no] + $payload)
            ->assertStatus(409);
        $this->assertSame(0, (int) $otherBuyer->fresh()->balance);
        $this->assertSame(Order::STATUS_PROCESSING, (int) $other->fresh()->status);
        $this->assertDatabaseMissing('v2_user_balance_log', ['order_no' => $other->trade_no]);
    }

    public function test_checkout_rejects_fee_overflow_before_issuing_quote(): void
    {
        $buyer = $this->user();
        $order = $this->order($buyer, $this->plan());
        $payment = \App\Models\Payment::create([
            'name' => 'fee-boundary',
            'payment' => 'EPay',
            'uuid' => 'fee-test',
            'config' => [],
            'enable' => true,
            'handling_fee_fixed' => 2147483647,
            'handling_fee_percent' => 100,
        ]);

        $this->expectException(\App\Exceptions\ApiException::class);
        \App\Models\OrderPaymentAttempt::quote($order, $payment, true);
    }

    public function test_manual_confirmation_rejects_stale_upgrade_credit(): void
    {
        $root = $this->root();
        $old = $this->plan();
        $buyer = $this->user(['plan_id' => $old->id]);
        $order = $this->order($buyer, $this->plan(), [
            'type' => Order::TYPE_UPGRADE,
            'surplus_amount' => 500,
            'surplus_basis' => ['mode' => 'time', 'plan' => $old->id],
            'surplus_order_ids' => [],
        ]);

        $this->postJson($root.'/paid', ['trade_no' => $order->trade_no])->assertStatus(500);
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
        $this->assertSame($old->id, (int) $buyer->fresh()->plan_id);
    }

    public function test_after_hooks_cannot_report_committed_order_as_failed(): void
    {
        $root = $this->root();
        $plan = $this->plan();
        $buyer = $this->user();
        $pending = $this->order($buyer, $plan, ['balance_amount' => 100]);
        $processing = $this->order($buyer, $plan, ['status' => Order::STATUS_PROCESSING]);
        $fail = static function (): void {
            throw new \RuntimeException('fixture after-hook failure');
        };
        HookManager::register('order.cancel.after', $fail);
        HookManager::register('order.open.after', $fail);
        try {
            $this->postJson($root.'/cancel', ['trade_no' => $pending->trade_no])->assertOk();
            $this->postJson($root.'/retry', ['trade_no' => $processing->trade_no])->assertOk();
        } finally {
            HookManager::remove('order.cancel.after');
            HookManager::remove('order.open.after');
        }

        $this->assertSame(Order::STATUS_CANCELLED, (int) $pending->fresh()->status);
        $this->assertSame(100, (int) $buyer->fresh()->balance);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $processing->fresh()->status);
    }

    public function test_nonzero_upgrade_checkout_revalidates_credit_basis(): void
    {
        $old = $this->plan(['name' => 'old', 'prices' => ['monthly' => 10, 'onetime' => 10]]);
        $new = $this->plan(['name' => 'new', 'prices' => ['monthly' => 20]]);
        $buyer = $this->user(['plan_id' => $old->id, 'expired_at' => time() + 15 * 86400,
            'transfer_enable' => 100 * 1073741824]);
        $source = $this->order($buyer, $old, ['status' => Order::STATUS_COMPLETED, 'total_amount' => 1000,
            'paid_at' => time() - 15 * 86400, 'created_at' => time() - 15 * 86400]);
        $pending = $this->order($buyer, $new, [
            'type' => Order::TYPE_UPGRADE,
            'total_amount' => 1500,
            'surplus_amount' => 500,
            'surplus_basis' => ['mode' => 'time', 'plan' => $old->id],
            'surplus_order_ids' => [$source->id],
        ]);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $pending->trade_no, 'method' => 999999])
            ->assertStatus(400)->assertJsonPath('message', __('Payment method is not available'));
        $this->assertSame(Order::STATUS_PENDING, (int) $pending->fresh()->status);

        $source->update(['status' => Order::STATUS_DISCOUNTED]);
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $pending->trade_no, 'method' => 999999])
            ->assertStatus(400)
            ->assertJsonPath('message', __('无法核对原套餐折抵依据，请先取消此订单，再重新下单。'));
        $this->assertSame(Order::STATUS_PENDING, (int) $pending->fresh()->status);

        $oncePlan = $this->plan(['name' => 'once', 'prices' => ['onetime' => 10]]);
        $onceBuyer = $this->user(['plan_id' => $oncePlan->id, 'expired_at' => null,
            'transfer_enable' => 100 * 1073741824, 'u' => 95 * 1073741824]);
        $onceSource = $this->order($onceBuyer, $oncePlan, [
            'period' => Plan::PERIOD_ONETIME,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 1000,
            'paid_at' => time() - 86400,
            'created_at' => time() - 86400,
        ]);
        $oncePending = $this->order($onceBuyer, $new, [
            'type' => Order::TYPE_UPGRADE,
            'total_amount' => 1000,
            'surplus_amount' => 500,
            'surplus_basis' => ['mode' => 'once', 'plan' => $oncePlan->id, 'quota' => 100],
            'surplus_order_ids' => [$onceSource->id],
        ]);
        Sanctum::actingAs($onceBuyer);
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $oncePending->trade_no, 'method' => 999999])
            ->assertStatus(400)
            ->assertJsonPath('message', __('套餐用量已变化，原折抵金额不足。请先取消此订单，再重新下单。'));
        $this->assertSame(Order::STATUS_PENDING, (int) $oncePending->fresh()->status);
    }

    public function test_zero_amount_upgrade_checkout_revalidates_credit_basis(): void
    {
        $old = $this->plan(['name' => 'old', 'prices' => ['monthly' => 10]]);
        $new = $this->plan(['name' => 'new', 'prices' => ['monthly' => 20]]);
        $buyer = $this->user(['plan_id' => $old->id, 'expired_at' => time() + 15 * 86400,
            'transfer_enable' => 100 * 1073741824]);
        $source = $this->order($buyer, $old, ['status' => Order::STATUS_DISCOUNTED, 'total_amount' => 1000,
            'paid_at' => time() - 15 * 86400, 'created_at' => time() - 15 * 86400]);
        $pending = $this->order($buyer, $new, [
            'type' => Order::TYPE_UPGRADE,
            'total_amount' => 0,
            'surplus_amount' => 500,
            'surplus_basis' => ['mode' => 'time', 'plan' => $old->id],
            'surplus_order_ids' => [$source->id],
        ]);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $pending->trade_no])
            ->assertStatus(400)
            ->assertJsonPath('message', __('无法核对原套餐折抵依据，请先取消此订单，再重新下单。'));
        $this->assertSame(Order::STATUS_PENDING, (int) $pending->fresh()->status);
        $this->assertSame($old->id, (int) $buyer->fresh()->plan_id);
    }
}
