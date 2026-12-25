<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Withdrawal;
use App\Models\WithdrawalEvent;
use App\Models\WithdrawalMessage;
use App\Models\CommissionBalanceLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WithdrawalController extends Controller
{
    public function fetch(Request $request)
    {
        $query = Withdrawal::with(['user', 'reviewOperator', 'paymentOperator']);
        if ($request->filled('status')) $query->where('status', $request->input('status'));
        if ($request->filled('email')) {
            $email = trim($request->input('email'));
            $query->whereHas('user', fn ($q) => $q->where('email', 'like', "%{$email}%"));
        }
        if ($request->filled('user_id')) $query->where('user_id', $request->integer('user_id'));
        if ($request->filled('withdraw_method')) $query->where('withdraw_method', $request->input('withdraw_method'));
        $page = $query->latest('updated_at')->paginate(
            min(100, max(1, $request->integer('pageSize', 20))),
            ['*'],
            'page',
            max(1, $request->integer('current', 1))
        );

        return response([
            'data' => collect($page->items())->map(fn (Withdrawal $w) => $this->summary($w))->all(),
            'total' => $page->total(),
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function detail(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $withdrawal = Withdrawal::with(['user', 'reviewOperator', 'paymentOperator'])->find($request->integer('id'));
        if (!$withdrawal) return $this->fail([404, '提现申请不存在']);
        return $this->success($this->summary($withdrawal, true));
    }

    public function review(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|min:1',
            'action' => 'required|in:approve,reject',
            'remark' => 'nullable|string|max:1000',
        ]);
        if ($request->input('action') === 'reject' && !trim((string) $request->input('remark'))) {
            return $this->fail([422, '拒绝申请时必须填写原因']);
        }
        $operatorId = $request->user()->id;
        $result = DB::transaction(function () use ($request, $operatorId) {
            $withdrawal = Withdrawal::whereKey($request->integer('id'))->lockForUpdate()->first();
            if (!$withdrawal) return 'missing';
            if ($withdrawal->status !== Withdrawal::STATUS_PENDING_REVIEW) return 'conflict';
            $withdrawal->review_operator_id = $operatorId;
            $withdrawal->reviewed_at = time();
            $withdrawal->review_remark = trim((string) $request->input('remark')) ?: null;
            if ($request->input('action') === 'approve') {
                $withdrawal->status = Withdrawal::STATUS_PENDING_PAYMENT;
                $title = '审核通过';
                $description = '申请审核通过，等待打款';
                $eventType = 'review_approved';
            } else {
                $user = User::whereKey($withdrawal->user_id)->lockForUpdate()->first();
                if (!$user) return 'missing_user';
                $user->commission_balance = (int) $user->commission_balance + (int) $withdrawal->amount;
                $user->save();
                CommissionBalanceLog::record($user, (int) $withdrawal->amount, CommissionBalanceLog::TYPE_WITHDRAWAL_RETURN, (string) $withdrawal->id, '提现审核拒绝，佣金退回');
                $withdrawal->status = Withdrawal::STATUS_REJECTED;
                $title = '审核拒绝';
                $description = trim((string) $request->input('remark'));
                $eventType = 'review_rejected';
            }
            $withdrawal->updated_at = time();
            $withdrawal->save();
            $this->event($withdrawal, $eventType, $withdrawal->status, $title, $description, $operatorId);
            $this->systemMessage($withdrawal, $operatorId, $title . "\n" . $description);
            return $withdrawal;
        });
        if ($result === 'missing') return $this->fail([404, '提现申请不存在']);
        if ($result === 'missing_user') return $this->fail([404, '申请用户不存在']);
        if ($result === 'conflict') return $this->fail([409, '该申请已审核或状态已变化']);
        return $this->success($this->summary($result, true));
    }

    public function payment(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|min:1',
            'result' => 'required|in:paid,failed',
            'reference' => 'nullable|string|max:191',
            'remark' => 'nullable|string|max:1000',
        ]);
        if ($request->input('result') === 'failed' && !trim((string) $request->input('remark'))) {
            return $this->fail([422, '打款失败时必须填写原因']);
        }
        $operatorId = $request->user()->id;
        $result = DB::transaction(function () use ($request, $operatorId) {
            $withdrawal = Withdrawal::whereKey($request->integer('id'))->lockForUpdate()->first();
            if (!$withdrawal) return 'missing';
            if (!in_array($withdrawal->status, [Withdrawal::STATUS_PENDING_PAYMENT, Withdrawal::STATUS_PAYMENT_FAILED], true)) return 'conflict';
            $paid = $request->input('result') === 'paid';
            $withdrawal->status = $paid ? Withdrawal::STATUS_PAID : Withdrawal::STATUS_PAYMENT_FAILED;
            $withdrawal->payment_operator_id = $operatorId;
            $withdrawal->paid_at = $paid ? time() : null;
            $withdrawal->payment_reference = $request->input('reference') ?: null;
            $withdrawal->payment_remark = trim((string) $request->input('remark')) ?: null;
            $withdrawal->updated_at = time();
            $withdrawal->save();
            $title = $paid ? '打款完成' : '打款失败';
            $description = $paid
                ? '提现已完成打款' . ($withdrawal->payment_reference ? '，流水号：' . $withdrawal->payment_reference : '')
                : (string) $request->input('remark');
            $this->event($withdrawal, $paid ? 'payment_paid' : 'payment_failed', $withdrawal->status, $title, $description, $operatorId);
            $this->systemMessage($withdrawal, $operatorId, $title . "\n" . $description);
            return $withdrawal;
        });
        if ($result === 'missing') return $this->fail([404, '提现申请不存在']);
        if ($result === 'conflict') return $this->fail([409, '该申请当前状态不能登记打款']);
        return $this->success($this->summary($result, true));
    }

    public function messages(Request $request, int $id)
    {
        $withdrawal = Withdrawal::find($id);
        if (!$withdrawal) return $this->fail([404, '提现申请不存在']);
        $messages = $withdrawal->messages()->orderBy('id')->get()->map(fn (WithdrawalMessage $m) => $this->messageData($m))->all();
        return $this->success($messages);
    }

    public function reply(Request $request, int $id)
    {
        $request->validate(['message' => 'required|string|max:2000']);
        $withdrawal = Withdrawal::find($id);
        if (!$withdrawal) return $this->fail([404, '提现申请不存在']);
        if (!in_array($withdrawal->status, [Withdrawal::STATUS_PENDING_REVIEW, Withdrawal::STATUS_PENDING_PAYMENT, Withdrawal::STATUS_PAYMENT_FAILED], true)) {
            return $this->fail([409, '当前申请已结束，无法回复']);
        }
        $message = WithdrawalMessage::create([
            'withdrawal_id' => $withdrawal->id,
            'user_id' => $request->user()->id,
            'sender_type' => 'admin',
            'message' => trim($request->input('message')),
            'created_at' => time(),
        ]);
        return $this->success($this->messageData($message));
    }

    private function summary(Withdrawal $w, bool $withDetails = false): array
    {
        $data = [
            'id' => $w->id,
            'user_id' => $w->user_id,
            'user' => $w->user ? ['id' => $w->user->id, 'email' => $w->user->email, 'commission_balance' => (int) $w->user->commission_balance] : null,
            'amount' => (int) $w->amount,
            'withdraw_method' => $w->withdraw_method,
            'withdraw_account' => $w->withdraw_account,
            'status' => $w->status,
            'status_text' => Withdrawal::STATUS_MAP[$w->status] ?? $w->status,
            'review_remark' => $w->review_remark,
            'payment_remark' => $w->payment_remark,
            'created_at' => (int) $w->created_at,
            'updated_at' => (int) $w->updated_at,
            'review_operator' => $w->reviewOperator ? ['id' => $w->reviewOperator->id, 'email' => $w->reviewOperator->email] : null,
            'reviewed_at' => $w->reviewed_at ? (int) $w->reviewed_at : null,
            'payment_operator' => $w->paymentOperator ? ['id' => $w->paymentOperator->id, 'email' => $w->paymentOperator->email] : null,
            'paid_at' => $w->paid_at ? (int) $w->paid_at : null,
            'payment_reference' => $w->payment_reference,
        ];
        if ($withDetails) {
            $data['messages'] = $w->messages()->orderBy('id')->get()->map(fn (WithdrawalMessage $m) => $this->messageData($m))->all();
            $data['timeline'] = $w->events()->orderBy('id')->get()->map(fn (WithdrawalEvent $event) => [
                'id' => $event->id,
                'type' => $event->type,
                'status' => $event->status,
                'title' => $event->title,
                'description' => $event->description,
                'actor_type' => $event->actor_type,
                'actor_id' => $event->actor_id,
                'created_at' => (int) $event->created_at,
            ])->all();
        }
        return $data;
    }

    private function messageData(WithdrawalMessage $message): array
    {
        return [
            'id' => $message->id,
            'withdrawal_id' => $message->withdrawal_id,
            'user_id' => $message->user_id,
            'sender_type' => $message->sender_type,
            'message' => $message->message,
            'created_at' => (int) $message->created_at,
        ];
    }

    private function event(Withdrawal $withdrawal, string $type, string $status, string $title, string $description, int $operatorId): void
    {
        WithdrawalEvent::create([
            'withdrawal_id' => $withdrawal->id,
            'type' => $type,
            'status' => $status,
            'title' => $title,
            'description' => $description,
            'actor_type' => 'admin',
            'actor_id' => $operatorId,
            'created_at' => time(),
        ]);
    }

    private function systemMessage(Withdrawal $withdrawal, int $operatorId, string $message): void
    {
        WithdrawalMessage::create([
            'withdrawal_id' => $withdrawal->id,
            'user_id' => $operatorId,
            'sender_type' => 'system',
            'message' => $message,
            'created_at' => time(),
        ]);
    }
}
