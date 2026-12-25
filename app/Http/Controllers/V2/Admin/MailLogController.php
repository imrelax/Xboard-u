<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\MailLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class MailLogController extends Controller
{
    public function fetch(Request $request)
    {
        $params = $request->validate([
            'current' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'email' => ['sometimes', 'nullable', 'string', 'max:64'],
            'template_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', 'in:success,failed'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $query = MailLog::query()
            ->select(['id', 'email', 'subject', 'template_name', 'error', 'created_at', 'updated_at']);

        if (!empty($params['email'])) {
            $query->where('email', 'like', '%' . $params['email'] . '%');
        }

        if (!empty($params['template_name'])) {
            $query->where('template_name', 'like', '%' . $params['template_name'] . '%');
        }

        if (($params['status'] ?? null) === 'success') {
            $query->whereNull('error');
        } elseif (($params['status'] ?? null) === 'failed') {
            $query->whereNotNull('error');
        }

        if (!empty($params['start_date'])) {
            $query->where('created_at', '>=', Carbon::parse($params['start_date'])->startOfDay()->timestamp);
        }

        if (!empty($params['end_date'])) {
            $query->where('created_at', '<=', Carbon::parse($params['end_date'])->endOfDay()->timestamp);
        }

        $page = $query
            ->orderByDesc('id')
            ->paginate(
                perPage: (int) ($params['page_size'] ?? 20),
                columns: ['*'],
                pageName: 'page',
                page: (int) ($params['current'] ?? 1)
            );

        return response()->json([
            'data' => $page->items(),
            'total' => $page->total(),
        ]);
    }
}
