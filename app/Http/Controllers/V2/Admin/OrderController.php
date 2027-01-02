<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderAssign;
use App\Http\Requests\Admin\OrderUpdate;
use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\CompletedOrderRefund;
use App\Services\PlanService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{

    public function detail(Request $request)
    {
        $id = $this->positiveIntInput($request->input('id'));
        $order = $id === null ? null : Order::with(['user', 'plan', 'commission_log', 'invite_user'])->find($id);
        if (!$order)
            return $this->fail([400202, '订单不存在']);
        if ($order->surplus_order_ids) {
            $order['surplus_orders'] = Order::whereIn('id', $order->surplus_order_ids)->get();
        }
        $order['period'] = PlanService::getLegacyPeriod((string) $order->period);
        $order->makeVisible(['reset_refund_reference', 'reset_refund_operator_id', 'completed_at']);
        return $this->success($order);
    }

    public function fetch(Request $request)
    {
        [$current, $pageSize] = \App\Support\AdminListQuery::paginateParams($request, 'current', 'pageSize', 10, 100);
        $orderModel = Order::with('plan:id,name');

        if ($request->boolean('is_commission')) {
            $orderModel->whereNotNull('invite_user_id')
                ->whereIn('status', [Order::STATUS_PROCESSING, ...Order::COMMISSION_ELIGIBLE_STATUSES])
                ->where('commission_balance', '>', 0);
        }

        $this->applyFiltersAndSorts($request, $orderModel);

        /** @var \Illuminate\Pagination\LengthAwarePaginator $paginatedResults */
        $paginatedResults = $orderModel
            ->latest('created_at')
            ->paginate(
                perPage: $pageSize,
                page: $current
            );
        $paginatedResults->getCollection()->transform(function ($order) {
            $orderArray = $order->makeVisible('completed_at')->toArray();
            $orderArray['period'] = PlanService::getLegacyPeriod((string) $order->period);
            return $orderArray;
        });

        return $this->paginate($paginatedResults);
    }

    private function applyFiltersAndSorts(Request $request, Builder $builder): void
    {
        \App\Support\AdminListQuery::validate($request, 'id invite_user_id user_id plan_id coupon_id payment_id type period trade_no callback_no total_amount handling_amount discount_amount surplus_amount surplus_credit refund_amount balance_amount status commission_status commission_balance actual_commission_balance paid_at created_at updated_at');
        $this->applyFilters($request, $builder);
        $this->applySorting($request, $builder);
    }

    private function applyFilters(Request $request, Builder $builder): void
    {
        if (!$request->has('filter')) {
            return;
        }

        collect($request->input('filter'))->each(function ($filter) use ($builder) {
            $field = $filter['id'] === 'refund_amount' ? 'surplus_credit' : $filter['id'];
            $value = $field === 'period' ? $this->normalizePeriodFilter($filter['value']) : $filter['value'];

            $builder->where(function ($query) use ($field, $value) {
                $this->buildFilterQuery($query, $field, $value);
            });
        });
    }

    private function normalizePeriodFilter(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->normalizePeriodValue($item), $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        if (!str_contains($value, ':')) {
            return $this->normalizePeriodValue($value);
        }
        [$operator, $filterValue] = explode(':', $value, 2);
        $normalized = $this->normalizePeriodValue($filterValue);
        return $normalized === $filterValue ? $value : $operator . ':' . $normalized;
    }

    private function normalizePeriodValue(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        return Plan::LEGACY_PERIOD_MAPPING[$value] ?? $value;
    }

    private function buildFilterQuery(Builder $query, string $field, mixed $value): void
    {
        $isNumber = !in_array($field, ['trade_no', 'callback_no', 'period'], true);
        if (is_array($value)) {
            if ($isNumber) {
                $integers = array_map(static function ($item): int {
                    if (!is_int($item) && !is_string($item)) {
                        throw ValidationException::withMessages(['filter' => 'Expected an integer value.']);
                    }
                    $text = (string) $item;
                    if (!preg_match('/^([+-]?)([0-9]+)$/D', $text, $parts)) {
                        throw ValidationException::withMessages(['filter' => 'Expected an integer value.']);
                    }
                    $number = filter_var($parts[1].(ltrim($parts[2], '0') ?: '0'), FILTER_VALIDATE_INT);
                    if ($number === false) {
                        throw ValidationException::withMessages(['filter' => 'Integer is out of range.']);
                    }
                    return $number;
                }, $value);
                $query->whereIntegerInRaw($field, $integers);
            } else {
                $query->whereIn($field, $value);
            }
            return;
        }

        // Handle operator-based filtering
        if (!is_string($value) || !str_contains($value, ':')) {
            $query->where($field, 'like', "%{$value}%");
            return;
        }

        [$operator, $filterValue] = explode(':', $value, 2);
        if (strtolower($operator) === 'null') {
            $query->whereNull($field);
            return;
        }
        if (strtolower($operator) === 'notnull') {
            $query->whereNotNull($field);
            return;
        }

        $operator = strtolower($operator);
        $comparison = match ($operator) {
            'eq' => '=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=',
            'notlike' => 'not like', default => 'like',
        };
        if ($isNumber && !str_contains($comparison, 'like')) {
            if (strlen($filterValue) > 65 || !preg_match('/^[+-]?[0-9]+(?:\.[0-9]+)?$/D', $filterValue)) {
                throw ValidationException::withMessages(['filter' => 'Expected a numeric comparison value.']);
            }
            // PostgreSQL infers the column's integer type for a bare parameter. A
            // fractional or wide threshold is valid even if no row can equal it.
            if ($query->getConnection()->getDriverName() === 'pgsql' && !preg_match('/^[+-]?[0-9]{1,9}$/D', $filterValue)) {
                $column = $query->getQuery()->getGrammar()->wrap($field);
                $query->whereRaw("$column $comparison CAST(? AS NUMERIC)", [$filterValue]);
                return;
            }
        }
        $query->where($field, $comparison, in_array($operator, ['like', 'notlike'], true) ? "%{$filterValue}%" : $filterValue);
    }

    private function applySorting(Request $request, Builder $builder): void
    {
        if (!$request->has('sort')) {
            return;
        }

        collect($request->input('sort'))->each(function ($sort) use ($builder) {
            $field = $sort['id'] === 'refund_amount' ? 'surplus_credit' : $sort['id'];
            $direction = filter_var($sort['desc'], FILTER_VALIDATE_BOOLEAN) ? 'DESC' : 'ASC';
            $builder->orderBy($field, $direction);
        });
    }

    public function paid(Request $request)
    {
        $tradeNo = $this->scalarStringInput($request->input('trade_no'));
        if ($tradeNo === null) {
            return $this->fail([400202, '订单不存在']);
        }
        $order = Order::where('trade_no', $tradeNo)
            ->first();
        if (!$order) {
            return $this->fail([400202, '订单不存在']);
        }
        if ($order->status !== 0)
            return $this->fail([400, '只能对待支付的订单进行操作']);

        $admin = $request->user() ?? Auth::guard('sanctum')->user();
        $adminId = $admin instanceof User ? (int) $admin->id : 0;

        $orderService = new OrderService($order);
        if (!$orderService->paid('manual:' . $adminId . ':' . $order->trade_no)) {
            return $this->fail([500, '更新失败']);
        }
        return $this->success(true);
    }

    public function cancel(Request $request)
    {
        $tradeNo = $this->scalarStringInput($request->input('trade_no'));
        if ($tradeNo === null) {
            return $this->fail([400202, '订单不存在']);
        }
        $order = Order::where('trade_no', $tradeNo)
            ->first();
        if (!$order) {
            return $this->fail([400202, '订单不存在']);
        }
        if ($order->status !== 0)
            return $this->fail([400, '只能对待支付的订单进行操作']);

        $orderService = new OrderService($order);
        if (!$orderService->cancel()) {
            return $this->fail([400, '更新失败']);
        }
        return $this->success(true);
    }

    public function update(OrderUpdate $request)
    {
        $tradeNo = $this->scalarStringInput($request->input('trade_no'));
        if ($tradeNo === null) {
            return $this->fail([400202, '订单不存在']);
        }
        if ($request->has('status')) {
            return $this->fail([422, '订单状态不支持直接修改']);
        }
        $params = $request->only([
            'commission_status'
        ]);

        try {
            return DB::transaction(function () use ($params, $tradeNo) {
                $order = Order::where('trade_no', $tradeNo)->lockForUpdate()->first();
                if (!$order) {
                    return $this->fail([400202, '订单不存在']);
                }
                if ($params && (int) $order->commission_status === 2) {
                    return $this->fail([409, '佣金已发放，无法修改审批状态']);
                }
                if ((int) ($params['commission_status'] ?? 0) === 1
                    && !in_array((int) $order->status, Order::COMMISSION_ELIGIBLE_STATUSES, true)) {
                    return $this->fail([409, '仅已完成或已折抵的订单可批准佣金']);
                }
                if (!$order->update($params)) {
                    return $this->fail([500, '更新失败']);
                }
                return $this->success(true);
            });
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '更新失败']);
        }
    }

    public function assign(OrderAssign $request)
    {
        $plan = Plan::find($request->input('plan_id'));
        $user = User::byEmail($request->input('email'))->first();

        if (!$user) {
            return $this->fail([400202, '该用户不存在']);
        }

        if (!$plan) {
            return $this->fail([400202, '该订阅不存在']);
        }

        return DB::transaction(function () use ($request, $plan, $user) {
            $plan = PlanService::lockForSale($plan);
            $user = User::lockForUpdate()->findOrFail($user->id);
            if (app(UserService::class)->isNotCompleteOrderByUserId($user->id)) {
                return $this->fail([400, '该用户还有待支付的订单，无法分配']);
            }
            $order = new Order();
            $orderService = new OrderService($order);
            $order->user_id = $user->id;
            $order->plan_id = $plan->id;
            $period = $request->input('period');
            $order->period = PlanService::getPeriodKey((string) $period);
            if ($order->period === Plan::PERIOD_RESET_TRAFFIC && !PlanService::canPurchaseReset($plan, $user)) {
                return $this->fail([400, '该用户当前不符合该订阅的流量重置条件']);
            }
            (new PlanService($plan))->validateSeat($user, $order->period);
            $order->trade_no = Helper::guid();
            $order->total_amount = $request->input('total_amount');

            $hasActivePlan = $user->plan_id !== null && ($user->expired_at === null || $user->expired_at > time());
            if ($order->period === Plan::PERIOD_RESET_TRAFFIC) {
                $order->type = Order::TYPE_RESET_TRAFFIC;
            } else if ($hasActivePlan && $order->plan_id != $user->plan_id) {
                $order->type = Order::TYPE_UPGRADE;
            } else if ($hasActivePlan) {
                $order->type = Order::TYPE_RENEWAL;
            } else {
                $order->type = Order::TYPE_NEW_PURCHASE;
            }

            $orderService->setInvite($user);

            if (!$order->save()) {
                return $this->fail([500, '订单创建失败']);
            }
            return $this->success($order->trade_no);
        }, 3);
    }

    public function retry(Request $request)
    {
        $tradeNo = $this->scalarStringInput($request->input('trade_no'));
        if ($tradeNo === null) {
            return $this->fail([400202, '订单不存在']);
        }
        $order = Order::where('trade_no', $tradeNo)->first();
        if (!$order) {
            return $this->fail([400202, '订单不存在']);
        }
        if ((int) $order->status !== Order::STATUS_PROCESSING) {
            return $this->fail([400, '只能对开通中的订单进行操作']);
        }
        try {
            OrderHandleJob::dispatchSync($order->trade_no);
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '开通失败，请稍后重试']);
        }
        if ((int) $order->fresh()->status === Order::STATUS_COMPLETED) {
            return $this->success(true);
        }
        if (PlanService::getPeriodKey($order->period) === Plan::PERIOD_RESET_TRAFFIC) {
            return $this->fail([409, '用户当前订阅已变更或失效，已收款订单保持开通中，请核对订单后处理']);
        }
        return $this->fail([409, '当前订阅容量不足，订单保持开通中，将在有席位时自动开通']);
    }

    public function refundPreview(Request $request, CompletedOrderRefund $service)
    {
        return $this->success($service->preview($this->orderForRefund($request)));
    }

    public function startRefund(Request $request, CompletedOrderRefund $service)
    {
        $input = $request->validate(['method' => 'required|in:balance,original', 'reason' => 'required|string|max:500']);
        return $this->success($service->start(
            $this->orderForRefund($request), (int) $request->user()->id, $input['method'], $input['reason'], $this->refundReview($request),
        ));
    }

    public function confirmRefund(Request $request, CompletedOrderRefund $service)
    {
        $input = $request->validate(['reference' => 'required|string|max:128']);
        try {
            return $this->success($service->confirm(
                $this->orderForRefund($request), (int) $request->user()->id, $input['reference'],
            ));
        } catch (UniqueConstraintViolationException) {
            return $this->fail([409, '该退款凭证已关联其他订单']);
        }
    }

    public function resolveRefund(Request $request, CompletedOrderRefund $service)
    {
        $input = $request->validate(['resolution' => 'required|string|max:500']);
        return $this->success($service->resolve(
            $this->orderForRefund($request), (int) $request->user()->id, $input['resolution'], $this->refundReview($request),
        ));
    }

    private function refundReview(Request $request): ?array
    {
        $input = $request->validate([
            'review' => 'sometimes|array:revision,plan_id,expired_at,quota_gib,commission_action,commission_note',
            'review.revision' => 'required_with:review|string|size:64',
            'review.plan_id' => 'nullable|integer|min:1',
            'review.expired_at' => 'nullable|integer|between:1,2147483647',
            'review.quota_gib' => 'required_with:review|integer|between:0,1000000',
            'review.commission_action' => 'nullable|in:wallet,recovered',
            'review.commission_note' => 'required_if:review.commission_action,recovered|nullable|string|max:500',
        ]);
        $review = $input['review'] ?? null;
        if ($review !== null) {
            foreach (['plan_id', 'expired_at'] as $field) {
                if (!array_key_exists($field, $review)) {
                    throw ValidationException::withMessages(['review.'.$field => '请明确确认退款后的权益']);
                }
                $review[$field] = $review[$field] === null ? null : (int) $review[$field];
            }
            $review['quota_gib'] = (int) $review['quota_gib'];
        }
        return $review;
    }

    private function orderForRefund(Request $request): Order
    {
        $input = $request->validate(['trade_no' => 'required|string|max:64']);
        return Order::query()->useWritePdo()->where('trade_no', $input['trade_no'])->firstOrFail();
    }

    public function confirmResetRefund(Request $request)
    {
        $input = $request->validate([
            'trade_no' => 'required|string|max:64',
            'refund_reference' => 'nullable|string|max:128',
        ]);
        $order = Order::query()->useWritePdo()->where('trade_no', $input['trade_no'])->first();
        if (!$order) {
            return $this->fail([400202, '订单不存在']);
        }
        $reference = trim($input['refund_reference'] ?? '');

        try {
            (new OrderService($order))->confirmResetRefund((int) $request->user()->id, $reference === '' ? null : $reference);
        } catch (UniqueConstraintViolationException) {
            return $this->fail([409, '该退款凭证已关联其他订单']);
        }

        return $this->success(true);
    }

    private function positiveIntInput(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }
        return null;
    }

    private function scalarStringInput(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
