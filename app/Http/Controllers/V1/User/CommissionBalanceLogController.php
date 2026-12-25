<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\CommissionBalanceLog;
use Illuminate\Http\Request;

class CommissionBalanceLogController extends Controller
{
    public function fetch(Request $request)
    {
        $page = CommissionBalanceLog::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->paginate(
                min(100, max(1, $request->integer('page_size', 20))),
                ['id', 'amount', 'balance_after', 'type', 'reference', 'description', 'created_at'],
                'page',
                max(1, $request->integer('current', 1))
            );

        return response([
            'data' => $page->items(),
            'total' => $page->total(),
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'last_page' => $page->lastPage(),
        ]);
    }
}
