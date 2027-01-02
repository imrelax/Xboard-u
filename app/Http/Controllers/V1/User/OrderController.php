<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Jobs\OrderHandleJob;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\OrderSave;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserBalanceLog;
use App\Services\CouponService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PlanService;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate([
            'status' => 'nullable|integer|in:0,1,2,3,4,5,6',
        ]);
        $orders = Order::with(['plan', 'refund'])
            ->where('user_id', $request->user()->id)
            ->when($request->input('status') !== null, function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->orderBy('created_at', 'DESC')
            ->get();

        return $this->success(OrderResource::collection($orders));
    }

    public function detail(Request $request)
    {
        $request->validate([
            'trade_no' => 'required|string',
        ]);
        $order = Order::with(['payment', 'plan', 'refund'])
            ->where('user_id', $request->user()->id)
            ->where('trade_no', $request->input('trade_no'))
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist or has been paid')]);
        }
        $order['try_out_plan_id'] = (int) admin_setting('try_out_plan_id');
        if (!$order->plan && !in_array((int) $order->status, [Order::STATUS_REFUNDED, Order::STATUS_REFUND_PENDING], true)) {
            return $this->fail([400, __('Subscription plan does not exist')]);
        }
        if ($order->surplus_order_ids) {
            $order['surplus_orders'] = Order::whereIn('id', $order->surplus_order_ids)->get();
        }
        return $this->success(OrderResource::make($order));
    }

    public function save(OrderSave $request)
    {
        $request->validate([
            'plan_id' => 'required|exists:App\Models\Plan,id',
            'period' => 'required|string',
            'coupon_code' => 'nullable|string'
        ]);

        $user = User::findOrFail($request->user()->id);
        $userService = app(UserService::class);

        if ($userService->isNotCompleteOrderByUserId($user->id)) {
            throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
        }

        $plan = Plan::findOrFail($request->input('plan_id'));
        $order = OrderService::createFromRequest(
            $user,
            $plan,
            $request->input('period'),
            $request->input('coupon_code')
        );

        return $this->success($order->trade_no);
    }

    protected function applyCoupon(Order $order, string $couponCode): void
    {
        $couponService = new CouponService($couponCode);
        if (!$couponService->use($order)) {
            throw new ApiException(__('Coupon failed'));
        }
        $order->coupon_id = $couponService->getId();
    }

    protected function handleUserBalance(Order $order, User $user, UserService $userService): void
    {
        $remainingBalance = $user->balance - $order->total_amount;

        if ($remainingBalance > 0) {
            if (!$userService->addBalance($order->user_id, -$order->total_amount, UserBalanceLog::TYPE_PAYMENT, $order->trade_no)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $order->balance_amount = $order->total_amount;
            $order->total_amount = 0;
        } else {
            if (!$userService->addBalance($order->user_id, -$user->balance, UserBalanceLog::TYPE_PAYMENT, $order->trade_no)) {
                throw new ApiException(__('Insufficient balance'));
            }
            $order->balance_amount = $user->balance;
            $order->total_amount = $order->total_amount - $user->balance;
        }
    }

    public function checkout(Request $request)
    {
        $request->validate([
            'trade_no' => 'required|string',
            'method' => 'nullable|integer'
        ]);
        $tradeNo = $request->input('trade_no');
        $method = $request->input('method');
        [$order, $paymentService, $attempt] = DB::transaction(function () use ($tradeNo, $method, $request) {
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('v2_order')->where('trade_no', $tradeNo)->where('user_id', $request->user()->id)
                    ->where('status', Order::STATUS_PENDING)->update(['status' => DB::raw('status')]);
            }
            $order = Order::where('trade_no', $tradeNo)->where('user_id', $request->user()->id)
                ->where('status', Order::STATUS_PENDING)->lockForUpdate()->first();
            if (!$order) {
                throw new ApiException(__('Order does not exist or has been paid'));
            }
            if ($order->total_amount < 0) {
                throw new ApiException(__('Order amount is invalid'));
            }
            PlanService::validateCheckoutCapacity($order);
            if ((int) $order->total_amount === 0) {
                (new OrderService($order))->confirmZeroPayment();
                return [$order, null, null];
            }
            (new OrderService($order))->validateUpgradeCredit();
            $payment = Payment::query()->useWritePdo()->sharedLock()->find($method);
            if (!$payment || !$payment->enable) {
                throw new ApiException(__('Payment method is not available'));
            }
            $paymentService = new PaymentService($payment->payment, $payment->id);
            $attempt = OrderPaymentAttempt::quote($order, $payment, $paymentService->supportsAttemptReferences(), $paymentService->quoteCurrency());
            $order->payment_id = $payment->id;
            $order->payment_name = $payment->name;
            $order->handling_amount = $attempt->handling_amount;
            $order->saveOrFail();
            return [$order, $paymentService, $attempt];
        }, 3);

        if ($attempt === null) {
            try {
                OrderHandleJob::dispatchSync($order->trade_no);
            } catch (\Throwable $e) {
                Log::error($e);
            }
            return response([
                'type' => -1,
                'data' => true
            ]);
        }
        $result = $paymentService->pay([
            'trade_no' => $tradeNo,
            'merchant_reference' => $attempt->merchant_reference,
            'quote_currency' => $attempt->quote_currency,
            'total_amount' => $attempt->total_amount + (int) $attempt->handling_amount,
            'user_id' => $order->user_id,
            'stripe_token' => $request->input('token'),
            'frontend_origin' => $request->input('frontend_origin')
        ]);
        return response([
            'type' => $result['type'],
            'data' => $result['data']
        ]);
    }

    public function check(Request $request)
    {
        $tradeNo = $request->input('trade_no');
        if (!is_string($tradeNo) || $tradeNo === '') {
            return $this->fail([400, __('Order does not exist')]);
        }
        $order = Order::where('trade_no', $tradeNo)
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        return $this->success($order->status);
    }

    public function getPaymentMethod()
    {
        $availableMethods = PaymentService::getAllPaymentMethodNames();
        $methods = Payment::select([
            'id',
            'name',
            'payment',
            'icon',
            'handling_fee_fixed',
            'handling_fee_percent'
        ])
            ->where('enable', 1)
            ->orderBy('sort', 'ASC')
            ->get()
            ->map(function (Payment $payment) {
                $payment->payment = PaymentService::resolvePaymentMethod((string) $payment->payment);
                return $payment;
            })
            ->filter(fn (Payment $payment) => in_array($payment->payment, $availableMethods, true))
            ->values();

        return $this->success($methods);
    }

    public function cancel(Request $request)
    {
        $tradeNo = $request->input('trade_no');
        if (!is_string($tradeNo) || $tradeNo === '') {
            return $this->fail([422, __('Invalid parameter')]);
        }
        $order = Order::where('trade_no', $tradeNo)
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        if ($order->status !== 0) {
            return $this->fail([400, __('You can only cancel pending orders')]);
        }
        $orderService = new OrderService($order);
        if (!$orderService->cancel()) {
            return $this->fail([400, __('Cancel failed')]);
        }
        return $this->success(true);
    }
}
