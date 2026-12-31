<?php

namespace Tests\Feature\Order;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SubscriptionCalendarTest extends TestCase
{
    use RefreshDatabase;

    public static function dates(): array
    {
        return [
            'non-leap January' => ['2031-01-31 13:45:12', 'month_price', '2031-02-28 13:45:12'],
            'leap January' => ['2032-01-31 13:45:12', 'monthly', '2032-02-29 13:45:12'],
            'March to April' => ['2032-03-31 13:45:12', 'monthly', '2032-04-30 13:45:12'],
            'leap anniversary' => ['2032-02-29 13:45:12', 'yearly', '2033-02-28 13:45:12'],
            'quarterly' => ['2032-01-31 13:45:12', 'quarterly', '2032-04-30 13:45:12'],
            'regular day' => ['2032-01-15 13:45:12', 'monthly', '2032-02-15 13:45:12'],
        ];
    }

    #[DataProvider('dates')]
    public function test_renewal_clamps_to_last_valid_day_without_rewriting_existing_expiry(string $start, string $period, string $end): void
    {
        $plan = $this->createSalePlan(['name' => 'calendar', 'group_id' => 1, 'transfer_enable' => 10,
            'prices' => ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12],
            'show' => true, 'sell' => true, 'renew' => true, 'reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER]);
        $expiry = CarbonImmutable::parse($start, 'UTC')->timestamp;
        $user = User::withoutEvents(fn () => User::forceCreate([
            'email' => Str::random(10).'@example.test', 'password' => 'unused', 'uuid' => (string) Str::uuid(),
            'token' => Str::random(32), 'plan_id' => $plan->id, 'group_id' => 1,
            'expired_at' => $expiry, 'transfer_enable' => 1024,
        ]));
        $order = OrderService::createFromRequest($user, $plan, $period);
        $this->assertSame($expiry, $user->fresh()->expired_at);
        $order->update(['status' => Order::STATUS_PROCESSING]);
        (new OrderService($order))->open();
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertGreaterThan(0, $order->fresh()->completed_at);
        $expected = CarbonImmutable::parse($end, 'UTC')->timestamp;
        $this->assertSame($expected, $user->fresh()->expired_at);
        $this->assertSame($expected, (int) $order->fresh()->service_expires_at);
        $this->assertGreaterThan(0, (int) $order->fresh()->service_opened_at);
    }
}
