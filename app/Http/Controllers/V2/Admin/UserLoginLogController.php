<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\UserLoginLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class UserLoginLogController extends Controller
{
    public function fetch(Request $request)
    {
        $params = $request->validate([
            'current' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'client_type' => ['sometimes', 'nullable', 'in:web,app'],
            'login_method' => ['sometimes', 'nullable', 'in:password,email_link,quick_login,register'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $query = UserLoginLog::query()->with('user:id,email');
        foreach (['user_id', 'client_type', 'login_method'] as $filter) {
            if (!empty($params[$filter])) {
                $query->where($filter, $params[$filter]);
            }
        }
        if (!empty($params['start_date'])) {
            $query->where('login_at', '>=', Carbon::parse($params['start_date'])->startOfDay()->timestamp);
        }
        if (!empty($params['end_date'])) {
            $query->where('login_at', '<=', Carbon::parse($params['end_date'])->endOfDay()->timestamp);
        }

        $page = $query->orderByDesc('login_at')->orderByDesc('id')->paginate(
            (int) ($params['page_size'] ?? 20), ['*'], 'page', (int) ($params['current'] ?? 1)
        );

        return response()->json(['data' => $page->items(), 'total' => $page->total()]);
    }
}
