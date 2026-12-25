<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\CommissionBalanceLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CommissionBalanceLogController extends Controller
{
    public function fetch(Request $request)
    {
        $params = $request->validate([
            'current' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'type' => ['sometimes', 'nullable', 'in:earning,transfer,withdrawal,withdrawal_return,admin_adjustment'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $query = CommissionBalanceLog::query()->with('user:id,email');
        if (!empty($params['user_id'])) $query->where('user_id', $params['user_id']);
        if (!empty($params['type'])) $query->where('type', $params['type']);
        if (!empty($params['start_date'])) $query->where('created_at', '>=', Carbon::parse($params['start_date'])->startOfDay()->timestamp);
        if (!empty($params['end_date'])) $query->where('created_at', '<=', Carbon::parse($params['end_date'])->endOfDay()->timestamp);

        $page = $query->orderByDesc('id')->paginate(
            (int) ($params['page_size'] ?? 20), ['*'], 'page', (int) ($params['current'] ?? 1)
        );

        return response(['data' => $page->items(), 'total' => $page->total()]);
    }
}
