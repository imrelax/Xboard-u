<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserBalanceLog;
use Illuminate\Support\Facades\DB;

class CompletedOrderRefund
{
    public function __construct(private readonly RefundCommission $commission)
    {
    }

    public const ENTITLEMENTS = ['plan_id', 'group_id', 'expired_at', 'transfer_enable', 'speed_limit', 'device_limit'];

    public static function snapshot(User $user): array
    {
        $fields = [...self::ENTITLEMENTS, 'u', 'd', 'reset_count', 'next_reset_at', 'last_reset_at'];
        return array_map(fn ($value) => $value === null ? null : (int) $value, $user->only($fields));
    }

    public function preview(Order $order): array
    {
        $user = User::query()->useWritePdo()->findOrFail($order->user_id);
        $current = self::snapshot($user);
        $settled = (int) $order->commission_status === 2;
        $commissionPaid = $settled ? ($order->actual_commission_balance
            ?: CommissionLog::where('trade_no', $order->trade_no)->where('get_amount', '>', 0)->sum('get_amount')) : 0;
        return [
            'manual_allowed' => !$order->fulfillment_snapshot || (int) $order->commission_status === 2,
            'current_entitlement' => array_intersect_key($current, array_flip(self::ENTITLEMENTS)),
            'current_usage' => ['u' => $current['u'], 'd' => $current['d']],
            'review_revision' => $this->reviewRevision($user),
            'commission_settled' => $settled,
            'commission_paid' => $commissionPaid > 0 ? (int) $commissionPaid : null,
            'commission_debit_available' => $this->commission->debits($order) !== null,
            'balance_paid' => (int) $order->balance_amount,
            'channel_paid' => (int) $order->total_amount + (int) $order->handling_amount,
            'fee' => (int) $order->handling_amount,
            'can_return_to_channel' => (bool) $order->payment_id && ((int) $order->total_amount + (int) $order->handling_amount > 0),
            'refund' => $order->refund,
            ...$this->rollback($order, $user),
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

    private function reviewRevision(User $user): string
    {
        return hash('sha256', json_encode(array_intersect_key(self::snapshot($user), array_flip(self::ENTITLEMENTS)), JSON_THROW_ON_ERROR));
    }

    private function manualRollback(User $user, array $review): array
    {
        if ($review['revision'] !== $this->reviewRevision($user)) {
            throw new ApiException('客户权益已变化，请重新核对退款后的权益', 409);
        }
        $plan = $review['plan_id'] === null ? null : Plan::query()->useWritePdo()->find($review['plan_id']);
        if (($review['plan_id'] !== null && !$plan) || (!$plan && ($review['expired_at'] !== null || $review['quota_gib'] !== 0))) {
            throw new ApiException('请选择有效套餐；无套餐时配额必须为零且到期时间留空', 422);
        }
        return ['entitlement' => [
            'plan_id' => $plan?->id, 'group_id' => $plan?->group_id,
            'expired_at' => $review['expired_at'], 'transfer_enable' => $review['quota_gib'] * 1073741824,
            'speed_limit' => $plan?->speed_limit, 'device_limit' => $plan?->device_limit,
        ], 'usage' => []];
    }

    private function commissionDebits(Order $order, ?array $review): ?array
    {
        if ((int) $order->commission_status !== 2) {
            return [];
        }
        return match ($review['commission_action'] ?? null) {
            'wallet' => $this->commission->debits($order, lock: true),
            'recovered' => trim($review['commission_note'] ?? '') !== '' ? [] : null,
            default => null,
        };
    }

    public function start(Order $order, int $admin, string $method, string $reason, ?array $review = null): OrderRefund
    {
        return DB::transaction(function () use ($order, $admin, $method, $reason, $review) {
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
            if ($review && $order->fulfillment_snapshot && (int) $order->commission_status !== 2) {
                throw new ApiException('此订单不适用历史订单人工退款', 409);
            }
            $rollback = $review ? $this->manualRollback($user, $review) : $this->rollback($order, $user);
            if ($rollback['blocked'] ?? false) {
                throw new ApiException('订单需要人工复核：' . $rollback['blocked'], 409);
            }
            $cash = (int) $order->total_amount + (int) $order->handling_amount;
            $balance = (int) $order->balance_amount;
            if (min((int) $order->total_amount, (int) $order->handling_amount, $balance) < 0 || $cash + $balance <= 0) {
                throw new ApiException('订单没有有效的可退实收金额', 422);
            }
            $debits = $this->commissionDebits($order, $review);
            if ($debits === null) {
                throw new ApiException('已结算佣金尚未确认追回或无法从原钱包扣回', 409);
            }
            if ($method === 'original' && ($cash <= 0 || !$order->payment_id)) {
                throw new ApiException('该订单没有可原路退回的渠道实收', 422);
            }
            $refund = $order->refund()->create([
                'method' => $method, 'state' => 'pending', 'reason' => $reason,
                'balance_amount' => $balance + ($method === 'balance' ? $cash : 0),
                'channel_amount' => $method === 'original' ? $cash : 0, 'requested_by' => $admin,
                'manual_review' => $review,
            ]);
            $this->checkBalance($user, $refund);
            if ($method === 'balance') {
                $this->commission->reverse($debits, $order, $admin);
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
            try {
                $rollback = $refund->manual_review ? $this->manualRollback($user, $refund->manual_review) : $this->rollback($order, $user);
            } catch (ApiException) {
                $rollback = ['blocked' => true];
            }
            $debits = $this->commissionDebits($order, $refund->manual_review);
            if (($rollback['blocked'] ?? false) || $debits === null || (int) $user->balance > UserBalanceLog::MAX_BALANCE - $refund->balance_amount) {
                $refund->state = 'channel_refunded';
                $refund->saveOrFail();
                return $refund;
            }
            $this->commission->reverse($debits, $order, $admin);
            $this->complete($order, $user, $refund, $rollback, $admin);
            return $refund;
        }, 3);
    }

    public function resolve(Order $order, int $admin, string $resolution, ?array $review = null): OrderRefund
    {
        return DB::transaction(function () use ($order, $admin, $resolution, $review) {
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
            if ($refund->manual_review && !$review) {
                throw new ApiException('请重新确认退款后的权益和佣金处理', 422);
            }
            $debits = $this->commissionDebits($order, $review);
            if ($debits === null) {
                throw new ApiException('请先确认已结算佣金已追回', 409);
            }
            $rollback = $review ? $this->manualRollback($user, $review) : [
                'entitlement' => array_intersect_key(self::snapshot($user), array_flip(self::ENTITLEMENTS)),
                'usage' => [],
            ];
            $refund->manual_review = $review;
            $refund->resolution = $resolution;
            $this->commission->reverse($debits, $order, $admin);
            $this->complete($order, $user, $refund, $rollback, $admin);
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
        if ($order->invite_user_id || (int) $order->commission_status === 2) {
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
