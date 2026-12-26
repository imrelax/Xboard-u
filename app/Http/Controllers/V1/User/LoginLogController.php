<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\UserLoginLog;
use Illuminate\Http\Request;

class LoginLogController extends Controller
{
    public function fetch(Request $request)
    {
        $params = $request->validate([
            'current' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:20'],
        ]);

        $page = UserLoginLog::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('login_at')->orderByDesc('id')
            ->paginate(
                (int) ($params['page_size'] ?? 20),
                ['id', 'login_method', 'client_type', 'app_name', 'app_version', 'ip', 'login_at'],
                'page',
                (int) ($params['current'] ?? 1)
            );

        return response()->json(['data' => $page->items(), 'total' => $page->total()]);
    }
}
