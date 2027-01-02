<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserBalanceLog;
use Illuminate\Support\Facades\DB;

class CompletedOrderRefund
{
    public const ENTITLEMENTS = ['plan_id', 'group_id', 'expired_at', 'transfer_enable', 'speed_limit', 'device_limit'];

    public static function snapshot(User $user): array
    {
        $fields = [...self::ENTITLEMENTS, 'u', 'd', 'reset_count', 'next_reset_at', 'last_reset_at'];
        return array_map(fn ($value) => $value === null ? null : (int) $value, $user->only($fields));
    }

    public function preview(Order $order): array
    {
        return [
            'balance_paid' => (int) $order->balance_amount,
            'channel_paid' => (int) $order->total_amount + (int) $order->handling_amount,
            'fee' => (int) $order->handling_amount,
            'can_return_to_channel' => (bool) $order->payment_id && ((int) $order->total_amount + (int) $order->handling_amount > 0),
            'refund' => $order->refund,
            ...$this->rollback($order, User::query()->useWritePdo()->findOrFail($order->user_id)),
        ];
    }

    private function rollback(Order $order, User $user): array
    {
        $snapshot = $order->fulfillment_snapshot;
        $current = self::snapshot($user);
        $before = $snapshot['before'] ?? null;
        $after = $snapshot['after'] ?? null;
        $blocked = match (true) {
            (int) $order->commission_status === 2 => 'commission',
            !$before || !$after => 'snapshot',
            PlanService::getPeriodKey($order->period) === Plan::PERIOD_RESET_TRAFFIC,
            (int) $order->surplus_amount > 0, (int) $order->surplus_credit > 0, !empty($order->surplus_order_ids) => 'complex_order',
            (int) $order->total_amount < 0 || (int) $order->balance_amount < 0 || (int) $order->handling_amount < 0,
            (int) $order->total_amount + (int) $order->handling_amount + (int) $order->balance_amount === 0 => 'amount',
            $before['plan_id'] !== null && !Plan::query()->whereKey($before['plan_id'])->exists() => 'entitlement_changed',
            array_intersect_key($current, array_flip(self::ENTITLEMENTS)) != array_intersect_key($after, array_flip(self::ENTITLEMENTS)) => 'entitlement_changed',
            Order::query()->where('user_id', $user->id)->where('id', '!=', $order->id)
                ->where(fn ($query) => $query->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_REFUND_PENDING])
                    ->orWhere(fn ($later) => $later->whereNotNull('completed_at')->where(fn ($time) => $time
                        ->where('completed_at', '>', $order->completed_at)
                        ->orWhere(fn ($tie) => $tie->where('completed_at', $order->completed_at)->where('id', '>', $order->id)))))->exists() => 'later_order',
            $current['reset_count'] !== $after['reset_count'],
            $current['last_reset_at'] !== $after['last_reset_at'],
            $current['u'] < $after['u'] || $current['d'] < $after['d'],
            $before['next_reset_at'] !== null && $before['next_reset_at'] <= time(),
            $after['reset_count'] !== $before['reset_count'] && $before['plan_id'] !== null && $before['next_reset_at'] === null => 'traffic_cycle',
            default => null,
        };
        if ($blocked) {
            return ['blocked' => $blocked, 'entitlement' => null, 'usage' => null, 'excess' => null];
        }

        $u = (int) $current['u'];
        $d = (int) $current['d'];
        if ($after['reset_count'] !== $before['reset_count']) {
            if ($u > PHP_INT_MAX - (int) $before['u'] || $d > PHP_INT_MAX - (int) $before['d']) {
                return ['blocked' => 'traffic_cycle', 'entitlement' => null, 'usage' => null, 'excess' => null];
            }
            $u += (int) $before['u'];
            $d += (int) $before['d'];
        }
        if ($u > PHP_INT_MAX - $d) {
            return ['blocked' => 'traffic_cycle', 'entitlement' => null, 'usage' => null, 'excess' => null];
        }
        $entitlement = array_intersect_key($before, array_flip(self::ENTITLEMENTS));
        return [
            'blocked' => null, 'entitlement' => $entitlement,
            'usage' => ['u' => $u, 'd' => $d],
            'excess' => max(0, $u + $d - (int) $entitlement['transfer_enable']),
        ];
    }

    public function start(Order $order, int $admin, string $method, string $reason): OrderRefund
    {
        return DB::transaction(function () use ($order, $admin, $method, $reason) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->refund) {
                if ($order->refund->method !== $method) {
                    throw new ApiException('订单已有其他方式的退款记录', 409);
                }
                return $order->refund;
            }
            if ((int) $order->status !== Order::STATUS_COMPLETED || !$order->paid_at) {
                throw new ApiException('只有已收款且已完成的订单可以退款', 409);
            }

            $user = User::query()->lockForUpdate()->findOrFail($order->user_id);
            $rollback = $this->rollback($order, $user);
            if ($rollback['blocked']) {
                throw new ApiException('订单需要人工复核：' . $rollback['blocked'], 409);
            }
            $cash = (int) $order->total_amount + (int) $order->handling_amount;
            $balance = (int) $order->balance_amount;
            if ($method === 'original' && ($cash <= 0 || !$order->payment_id)) {
                throw new ApiException('该订单没有可原路退回的渠道实收', 422);
            }
            $refund = $order->refund()->create([
                'method' => $method, 'state' => 'pending', 'reason' => $reason,
                'balance_amount' => $balance + ($method === 'balance' ? $cash : 0),
                'channel_amount' => $method === 'original' ? $cash : 0, 'requested_by' => $admin,
            ]);
            $this->checkBalance($user, $refund);
            if ($method === 'balance') {
                $this->complete($order, $user, $refund, $rollback, $admin);
            } else {
                $order->status = Order::STATUS_REFUND_PENDING;
                $order->saveOrFail();
            }
            return $refund;
        }, 3);
    }

    public function confirm(Order $order, int $admin, string $reference): OrderRefund
    {
        return DB::transaction(function () use ($order, $admin, $reference) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $refund = $order->refund;
            if (!$refund || $refund->method !== 'original' || ($refund->channel_reference && $refund->channel_reference !== $reference)) {
                throw new ApiException('退款方式或渠道凭证与记录不符', 409);
            }
            if ($refund->state === 'completed') {
                return $refund;
            }
            if ((int) $order->status !== Order::STATUS_REFUND_PENDING) {
                throw new ApiException('订单退款状态已变化', 409);
            }
            $user = User::query()->lockForUpdate()->findOrFail($order->user_id);
            $refund->channel_reference = $reference;
            $refund->confirmed_by = $admin;
            $rollback = $this->rollback($order, $user);
            if ($rollback['blocked'] || (int) $user->balance > UserBalanceLog::MAX_BALANCE - $refund->balance_amount) {
                $refund->state = 'channel_refunded';
                $refund->saveOrFail();
                return $refund;
            }
            $this->complete($order, $user, $refund, $rollback, $admin);
            return $refund;
        }, 3);
    }

    public function resolve(Order $order, int $admin, string $resolution): OrderRefund
    {
        return DB::transaction(function () use ($order, $admin, $resolution) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $refund = $order->refund;
            if ($refund?->state === 'completed' && $refund->resolution !== null) {
                return $refund;
            }
            if ((int) $order->status !== Order::STATUS_REFUND_PENDING || $refund?->state !== 'channel_refunded') {
                throw new ApiException('只有渠道已退款且待处理的订单可以人工结案', 409);
            }
            $user = User::query()->lockForUpdate()->findOrFail($order->user_id);
            $this->checkBalance($user, $refund);
            $refund->resolution = $resolution;
            $this->complete($order, $user, $refund, [
                'entitlement' => array_intersect_key(self::snapshot($user), array_flip(self::ENTITLEMENTS)),
                'usage' => [],
            ], $admin);
            return $refund;
        }, 3);
    }

    private function checkBalance(User $user, OrderRefund $refund): void
    {
        if ((int) $user->balance > UserBalanceLog::MAX_BALANCE - $refund->balance_amount) {
            throw new ApiException('退款会超过账户余额上限', 409);
        }
    }

    private function complete(Order $order, User $user, OrderRefund $refund, array $rollback, int $admin): void
    {
        $user->forceFill($rollback['entitlement'] + $rollback['usage']);
        $user->balance = (int) $user->balance + $refund->balance_amount;
        $user->saveOrFail();
        if ($refund->balance_amount > 0) {
            UserBalanceLog::record($user, $refund->balance_amount, UserBalanceLog::TYPE_REFUND, $order->trade_no, $admin, $refund->reason);
        }
        if ($order->invite_user_id && in_array((int) $order->commission_status, [0, 1], true)) {
            $order->commission_status = 3;
        }
        $order->status = Order::STATUS_REFUNDED;
        $order->saveOrFail();
        $refund->restored_entitlement = $rollback['entitlement'];
        $refund->state = 'completed';
        $refund->refunded_at = time();
        $refund->confirmed_by = $admin;
        $refund->saveOrFail();
    }
}
