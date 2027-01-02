<?php

namespace Tests\Feature\Order;

use App\Models\Order;
use App\Models\User;
use App\Models\UserBalanceLog;
use App\Services\CompletedOrderRefund;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompletedOrderRefundTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::withoutEvents(fn () => User::create($attributes + [
            'uuid' => (string) Str::uuid(), 'email' => Str::random(12).'@example.test',
            'password' => 'fixture', 'token' => Str::random(32),
        ]));
    }

    private function fixture(bool $reset = false): array
    {
        $plan = $this->createSalePlan(['name' => 'Refund fixture', 'group_id' => 1, 'transfer_enable' => 2]);
        $user = $this->user([
            'plan_id' => $plan->id, 'group_id' => 1, 'transfer_enable' => 100,
            'expired_at' => time() + 86400, 'next_reset_at' => time() + 3600,
            'reset_count' => 1, 'u' => 60, 'd' => 20, 'balance' => 15,
        ]);
        $order = Order::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'trade_no' => Str::random(24),
            'period' => 'month_price', 'type' => $reset ? Order::TYPE_NEW_PURCHASE : Order::TYPE_RENEWAL,
            'status' => Order::STATUS_PROCESSING, 'paid_at' => time(), 'payment_id' => 1,
            'total_amount' => 100, 'handling_amount' => 5, 'balance_amount' => 20,
        ]);
        (new OrderService($order))->open();
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $user->refresh()->forceFill(['u' => $reset ? 35 : 95, 'd' => $reset ? 15 : 35])->saveQuietly();
        return [$user, $order->fresh()];
    }

    public function test_balance_refund_preserves_overage_and_is_idempotent_through_admin_api(): void
    {
        [$user, $order] = $this->fixture();
        Sanctum::actingAs($this->user(['is_admin' => true]));
        $base = '/api/v2/'.hash('crc32b', config('app.key')).'/order';
        $this->getJson($base.'/refundPreview?trade_no='.$order->trade_no)->assertOk()
            ->assertJsonPath('data.excess', 30)->assertJsonPath('data.channel_paid', 105);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($base.'/startRefund', [
                'trade_no' => $order->trade_no, 'method' => 'balance', 'reason' => 'Test',
            ])->assertOk()->assertJsonPath('data.state', 'completed');
        }
        $this->assertEquals([100, 95, 35, 140], array_values($user->fresh()->only(['transfer_enable', 'u', 'd', 'balance'])));
        $this->assertSame(1, UserBalanceLog::where('order_no', $order->trade_no)->where('type', UserBalanceLog::TYPE_REFUND)->count());
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/user/order/fetch?status=5')->assertOk()
            ->assertJsonPath('data.0.status', Order::STATUS_REFUNDED)
            ->assertJsonPath('data.0.refund.balance_amount', 125)
            ->assertJsonMissingPath('data.0.refund.reason');
    }

    public function test_original_refund_combines_same_cycle_usage_and_only_credits_the_balance_portion(): void
    {
        [$user, $order] = $this->fixture(reset: true);
        $refunds = app(CompletedOrderRefund::class);
        $pending = $refunds->start($order, 1, 'original', 'Test');
        $this->assertSame('pending', $pending->state);
        $this->assertSame(Order::STATUS_REFUND_PENDING, (int) $order->fresh()->status);
        $this->assertSame(15, (int) $user->fresh()->balance);
        $this->assertSame('completed', $refunds->confirm($order, 2, 'gateway-test')->state);
        $this->assertSame('completed', $refunds->confirm($order, 2, 'gateway-test')->state);
        $this->assertEquals([100, 95, 35, 35], array_values($user->fresh()->only(['transfer_enable', 'u', 'd', 'balance'])));
    }

    public function test_external_refund_receipt_survives_a_conflicting_entitlement_change(): void
    {
        [$user, $order] = $this->fixture();
        $refunds = app(CompletedOrderRefund::class);
        $refunds->start($order, 1, 'original', 'Test');
        $user->forceFill(['transfer_enable' => 1234])->saveQuietly();
        $refund = $refunds->confirm($order, 2, 'gateway-conflict');
        $this->assertSame('channel_refunded', $refund->state);
        $this->assertSame('gateway-conflict', $refund->channel_reference);
        $this->assertSame(Order::STATUS_REFUND_PENDING, (int) $order->fresh()->status);
        $this->assertSame(1234, (int) $user->fresh()->transfer_enable);
        $this->assertSame(15, (int) $user->fresh()->balance);
        $closed = $refunds->resolve($order, 3, 'Current entitlement reviewed');
        $this->assertSame('completed', $closed->state);
        $this->assertSame(1234, $closed->restored_entitlement['transfer_enable']);
        $this->assertSame(35, (int) $user->fresh()->balance);
        $this->assertSame(Order::STATUS_REFUNDED, (int) $order->fresh()->status);
    }
    public function test_legacy_manual_refund_debits_settled_commission_and_keeps_actual_usage(): void
    {
        [$user, $order] = $this->fixture();
        $inviter = $this->user(['commission_balance' => 40]);
        $order->update(['fulfillment_snapshot' => null, 'invite_user_id' => $inviter->id,
            'commission_status' => 2, 'actual_commission_balance' => 30]);
        \App\Models\CommissionLog::create(['trade_no' => $order->trade_no, 'user_id' => $user->id,
            'invite_user_id' => $inviter->id, 'get_amount' => 30, 'order_amount' => 100]);
        \App\Models\CommissionBalanceLog::record($inviter, 30, 'earning', $order->trade_no);
        $admin = $this->user(['is_admin' => true]);
        Sanctum::actingAs($admin);
        $base = '/api/v2/'.hash('crc32b', config('app.key')).'/order';
        $preview = $this->getJson($base.'/refundPreview?trade_no='.$order->trade_no)->assertOk()
            ->assertJsonPath('data.commission_debit_available', true)->json('data');
        $input = ['trade_no' => $order->trade_no, 'method' => 'balance', 'reason' => 'Legacy review',
            'review' => ['revision' => $preview['review_revision'], 'plan_id' => null, 'expired_at' => null, 'quota_gib' => 0]];
        $this->postJson($base.'/startRefund', $input)->assertStatus(409);
        $input['review']['commission_action'] = 'wallet';
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($base.'/startRefund', $input)->assertOk()->assertJsonPath('data.state', 'completed');
        }
        $this->assertEquals([0, 95, 35, 140], array_values($user->fresh()->only(['transfer_enable', 'u', 'd', 'balance'])));
        $this->assertSame(10, (int) $inviter->fresh()->commission_balance);
        $this->assertSame(1, \App\Models\CommissionBalanceLog::where('reference', $order->trade_no)->where('type', 'refund')->count());
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/user/order/fetch?status=5')->assertOk()
            ->assertJsonPath('data.0.refund.balance_amount', 125)->assertJsonMissingPath('data.0.refund.manual_review');
    }

    public function test_legacy_original_refund_applies_confirmed_entitlement_only_after_channel_receipt(): void
    {
        [$user, $order] = $this->fixture();
        $order->update(['fulfillment_snapshot' => null, 'payment_id' => null]);
        $refunds = app(CompletedOrderRefund::class);
        $preview = $refunds->preview($order);
        $this->assertTrue($preview['can_return_to_channel']);
        $review = ['revision' => $preview['review_revision'], 'plan_id' => $order->plan_id,
            'expired_at' => time() + 86400, 'quota_gib' => 1];
        $pending = $refunds->start($order, 1, 'original', 'Legacy review', $review);
        $this->assertSame('pending', $pending->state);
        $user->forceFill(['u' => 111])->saveQuietly();
        $completed = $refunds->confirm($order, 2, 'legacy-gateway-reference');
        $this->assertSame('completed', $completed->state);
        $this->assertSame(105, $completed->channel_amount);
        $this->assertSame(20, $completed->balance_amount);
        $this->assertEquals([1073741824, 111, 35, 35], array_values($user->fresh()->only(['transfer_enable', 'u', 'd', 'balance'])));
    }

    public function test_unrecoverable_settled_commission_requires_explicit_external_recovery_evidence(): void
    {
        [$user, $order] = $this->fixture();
        $order->update(['fulfillment_snapshot' => null, 'commission_status' => 2, 'actual_commission_balance' => 30]);
        $admin = $this->user(['is_admin' => true]);
        Sanctum::actingAs($admin);
        $base = '/api/v2/'.hash('crc32b', config('app.key')).'/order';
        $preview = $this->getJson($base.'/refundPreview?trade_no='.$order->trade_no)->assertOk()
            ->assertJsonPath('data.commission_debit_available', false)->json('data');
        $input = ['trade_no' => $order->trade_no, 'method' => 'balance', 'reason' => 'Legacy review',
            'review' => ['revision' => $preview['review_revision'], 'plan_id' => null, 'expired_at' => null,
                'quota_gib' => 0, 'commission_action' => 'wallet']];
        $this->postJson($base.'/startRefund', $input)->assertStatus(409);
        $input['review']['commission_action'] = 'recovered';
        $this->postJson($base.'/startRefund', $input)->assertStatus(422);
        $this->assertSame(15, (int) $user->fresh()->balance);
        $input['review']['commission_note'] = 'Full recovery verified on voucher REC-001';
        $this->postJson($base.'/startRefund', $input)->assertOk()
            ->assertJsonPath('data.manual_review.commission_note', 'Full recovery verified on voucher REC-001');
    }

}
