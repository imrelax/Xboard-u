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
            ->where('result', 'success')
            ->orderByDesc('login_at')->orderByDesc('id')
            ->paginate(
                (int) ($params['page_size'] ?? 20),
                ['id', 'login_method', 'client_type', 'app_name', 'app_version', 'ip', 'login_at'],
                'page',
                (int) ($params['current'] ?? 1)
            );

        // Retain the legacy web/app enum for existing user clients; expose the actual detection separately.
        $records = $page->getCollection()->map(function (UserLoginLog $record) {
            $record->setAttribute('detected_client_type', $record->client_type);
            if ($record->client_type === 'unknown') {
                $record->client_type = 'app';
            }
            return $record;
        });
        return response()->json(['data' => $records->all(), 'total' => $page->total()]);
    }
}
