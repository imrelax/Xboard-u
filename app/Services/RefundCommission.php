<?php

namespace App\Services;

use App\Models\CommissionBalanceLog;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\User;
use App\Models\UserBalanceLog;

final class RefundCommission
{
    public function debits(Order $order, bool $lock = false): ?array
    {
        if ((int) $order->commission_status !== 2) {
            return [];
        }
        $trade = $order->trade_no;
        $paid = CommissionLog::where('trade_no', $trade)->where('get_amount', '>', 0)
            ->get()->groupBy('invite_user_id')->map(fn ($entries) => (int) $entries->sum('get_amount'));
        if ($paid->isEmpty() || ($order->actual_commission_balance !== null && (int) $order->actual_commission_balance !== $paid->sum())) {
            return null;
        }

        $earnings = CommissionBalanceLog::where('reference', $trade)->where('type', CommissionBalanceLog::TYPE_EARNING)
            ->where('amount', '>', 0)->get()->groupBy('user_id');
        $transfers = UserBalanceLog::where('order_no', $trade)->where('type', UserBalanceLog::TYPE_COMMISSION_TRANSFER)
            ->where('amount', '>', 0)->get()->groupBy('user_id');
        $users = User::whereIn('id', $paid->keys())->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        $debits = [];
        foreach ($paid as $id => $amount) {
            $user = $users->get($id);
            $commission = (int) $earnings->get($id)?->sum('amount');
            $balance = (int) $transfers->get($id)?->sum('amount');
            if (!$user || (int) $id === (int) $order->user_id || $commission + $balance !== $amount || $user->commission_balance < $commission || $user->balance < $balance) {
                return null;
            }
            $debits[] = [$user, $commission, $balance];
        }
        return $debits;
    }

    public function reverse(array $debits, Order $order, int $admin): void
    {
        foreach ($debits as [$user, $commission, $balance]) {
            $user->commission_balance -= $commission;
            $user->balance -= $balance;
            $user->saveOrFail();
            CommissionBalanceLog::record($user, -$commission, 'refund', $order->trade_no, '订单退款扣回佣金');
            UserBalanceLog::record($user, -$balance, 'commission_refund', $order->trade_no, $admin, '订单退款扣回佣金');
        }
    }
}
