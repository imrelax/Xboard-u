<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\ComissionLogResource;
use App\Http\Resources\InviteCodeResource;
use App\Models\CommissionLog;
use App\Models\InviteCode;
use App\Models\Order;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InviteController extends Controller
{
    public function save(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $id = $request->user()->id;
            if (DB::getDriverName() === 'sqlite') {
                User::whereKey($id)->toBase()->update(['id' => DB::raw('id')]);
            }
            User::lockForUpdate()->findOrFail($id);
            if (InviteCode::where('user_id', $id)->where('status', 0)->count() >= admin_setting('invite_gen_limit', 5)) {
                return $this->fail([400, __('The maximum number of creations has been reached')]);
            }
            $inviteCode = new InviteCode();
            $inviteCode->user_id = $id;
            $inviteCode->code = Helper::randomChar(8);
            return $this->success($inviteCode->save());
        }, 3);
    }

    public function details(Request $request)
    {
        $current = $request->input('current') ? $request->input('current') : 1;
        $pageSize = $request->input('page_size') >= 10 ? $request->input('page_size') : 10;
        $builder = CommissionLog::where('invite_user_id', $request->user()->id)
            ->where('get_amount', '>', 0)
            ->orderBy('created_at', 'DESC');
        $total = $builder->count();
        $details = $builder->forPage($current, $pageSize)
            ->get();
        return response([
            'data' => ComissionLogResource::collection($details),
            'total' => $total
        ]);
    }

    public function fetch(Request $request)
    {
        $user = User::findOrFail($request->user()->id)
            ->load(['codes' => fn ($query) => $query->where('status', 0)]);
        $firstLevel = admin_setting('commission_distribution_enable', 0)
            ? (int) admin_setting('commission_distribution_l1') : 100;
        $pendingCommission = Order::whereIn('status', Order::COMMISSION_ELIGIBLE_STATUSES)
            ->whereIn('commission_status', [0, 1])
            ->where('invite_user_id', $user->id)
            // Settlement rounds each order's cumulative first-level share to whole cents.
            ->selectRaw('SUM(ROUND(1.0 * commission_balance * ? / 100)) AS pending', [$firstLevel])
            ->value('pending');
        $stat = [
            //已注册用户数
            (int)User::where('invite_user_id', $user->id)->count(),
            //有效的佣金
            (int)CommissionLog::where('invite_user_id', $user->id)
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')->from('v2_order')
                        ->whereColumn('v2_order.trade_no', 'v2_commission_log.trade_no')
                        ->where('v2_order.status', Order::STATUS_REFUNDED);
                })
                ->sum('get_amount'),
            //确认中的佣金
            (int) $pendingCommission,
            //佣金比例
            $user->effectiveCommissionRate(),
            //可用佣金
            (int)$user->commission_balance
        ];
        $data = [
            'codes' => InviteCodeResource::collection($user->codes),
            'stat' => $stat
        ];
        return $this->success($data);
    }
}
