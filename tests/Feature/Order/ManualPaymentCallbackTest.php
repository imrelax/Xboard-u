<?php

namespace Tests\Feature\Order;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ManualPaymentCallbackTest extends TestCase
{
    use RefreshDatabase;

    private function plan(?int $capacity = null): Plan
    {
        return Plan::create(['name' => 'manual', 'group_id' => 1, 'transfer_enable' => 100,
            'prices' => ['monthly' => 5, 'onetime' => 5, 'reset_traffic' => 1],
            'show' => true, 'sell' => true, 'renew' => true, 'capacity_limit' => $capacity]);
    }

    private function user(array $fields = []): User
    {
        return User::withoutEvents(fn () => User::create($fields + [
            'uuid' => (string) Str::uuid(), 'email' => Str::random(12) . '@example.test',
            'password' => 'fixture', 'token' => Str::random(32), 'balance' => 0,
        ]));
    }

    private function admin(): User
    {
        $admin = $this->user(['is_admin' => true]);
        Sanctum::actingAs($admin);
        return $admin;
    }

    private function endpoint(): string
    {
        return '/api/v2/' . hash('crc32b', config('app.key')) . '/order/paid';
    }

    public function test_admin_manual_payment_records_operator_and_marks_consecutive_orders(): void
    {
        $admin = $this->admin();
        $plan = $this->plan();
        $first = OrderService::createFromRequest($this->user(), $plan, 'monthly');
        $second = OrderService::createFromRequest($this->user(), $plan, 'monthly');

        $this->postJson($this->endpoint(), ['trade_no' => $first->trade_no])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->postJson($this->endpoint(), ['trade_no' => $second->trade_no])
            ->assertOk()->assertJsonPath('status', 'success');

        $first = $first->fresh();
        $second = $second->fresh();
        $this->assertSame('manual:' . $admin->id . ':' . $first->trade_no, $first->callback_no);
        $this->assertSame('manual:' . $admin->id . ':' . $second->trade_no, $second->callback_no);
        $this->assertNotSame($first->callback_no, $second->callback_no);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $first->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $second->status);
    }

    public function test_callback_no_already_bound_to_another_order_is_rejected(): void
    {
        $plan = $this->plan();
        $owner = $this->user();
        $claimer = $this->user();
        $bound = Order::create(['user_id' => $owner->id, 'plan_id' => $plan->id, 'trade_no' => 'bound-order',
            'status' => Order::STATUS_COMPLETED, 'type' => Order::TYPE_NEW_PURCHASE, 'period' => 'month_price',
            'total_amount' => 500, 'callback_no' => 'gateway-txn-1']);
        $pending = OrderService::createFromRequest($claimer, $plan, 'monthly');

        $this->assertFalse((new OrderService($pending))->paid('gateway-txn-1'));
        $this->assertSame(Order::STATUS_PENDING, (int) $pending->fresh()->status);
        $this->assertNull($pending->fresh()->callback_no);
        $this->assertSame('gateway-txn-1', $bound->fresh()->callback_no);
    }

    public function test_replaying_a_settled_order_callback_no_is_still_idempotent(): void
    {
        $plan = $this->plan();
        $order = Order::create(['user_id' => $this->user()->id, 'plan_id' => $plan->id, 'trade_no' => 'settled-order',
            'status' => Order::STATUS_PROCESSING, 'type' => Order::TYPE_NEW_PURCHASE, 'period' => 'month_price',
            'total_amount' => 500, 'callback_no' => 'gateway-txn-2']);

        $this->assertTrue((new OrderService($order))->paid('gateway-txn-2'));
        $this->assertSame(Order::STATUS_PROCESSING, (int) $order->fresh()->status);
        $this->assertSame('gateway-txn-2', $order->fresh()->callback_no);
    }

    public function test_manual_prefix_still_validates_checkout_capacity(): void
    {
        $plan = $this->plan(1);
        $winner = OrderService::createFromRequest($this->user(), $plan, 'monthly');
        $this->assertTrue((new OrderService($winner))->paid('manual:1:' . $winner->trade_no));

        $legacy = Order::create(['user_id' => $this->user()->id, 'plan_id' => $plan->id, 'trade_no' => 'legacy-over-capacity',
            'status' => Order::STATUS_PENDING, 'type' => Order::TYPE_NEW_PURCHASE, 'period' => 'month_price',
            'payment_id' => 21, 'total_amount' => 500]);

        $this->assertFalse((new OrderService($legacy))->paid('manual:1:legacy-over-capacity'));
        $this->assertSame(Order::STATUS_PENDING, (int) $legacy->fresh()->status);
        $this->assertNull($legacy->fresh()->callback_no);
    }
}