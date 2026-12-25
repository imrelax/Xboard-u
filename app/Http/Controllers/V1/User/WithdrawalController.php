<?php

namespace App\Http\Controllers\V1\User;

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
        $page = max(1, $request->integer('current', 1));
        $perPage = min(50, max(1, $request->integer('page_size', 10)));
        $query = Withdrawal::where('user_id', $request->user()->id);
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        $rows = $query->latest('updated_at')->paginate($perPage, ['*'], 'page', $page);

        return response([
            'data' => collect($rows->items())->map(fn (Withdrawal $withdrawal) => [
                'id' => $withdrawal->id,
                'status' => $withdrawal->status,
                'status_text' => Withdrawal::STATUS_MAP[$withdrawal->status] ?? $withdrawal->status,
                'amount' => (int) $withdrawal->amount,
                'withdraw_method' => $withdrawal->withdraw_method,
                'withdraw_account_masked' => $this->maskAccount($withdrawal->withdraw_account),
                'created_at' => (int) $withdrawal->created_at,
                'updated_at' => (int) $withdrawal->updated_at,
                'last_event_at' => (int) ($withdrawal->events()->latest('id')->value('created_at') ?? $withdrawal->created_at),
                'last_event_text' => $withdrawal->events()->latest('id')->value('title') ?? '申请已提交，等待审核',
                'unread_message_count' => 0,
            ])->all(),
            'total' => $rows->total(),
            'current_page' => $rows->currentPage(),
            'per_page' => $rows->perPage(),
            'last_page' => $rows->lastPage(),
        ]);
    }

    public function detail(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $withdrawal = Withdrawal::where('id', $request->integer('id'))
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$withdrawal) {
            return $this->error('WITHDRAWAL_NOT_FOUND', '提现申请不存在');
        }

        return $this->success($this->present($withdrawal));
    }

    public function create(Request $request)
    {
        $request->validate([
            'amount' => 'required|integer|min:1',
            'withdraw_method' => 'required|string|max:100',
            'withdraw_account' => 'required|string|max:255',
            'idempotency_key' => 'required|string|max:100',
        ]);

        if ((int) admin_setting('withdraw_close_enable', 0)) {
            return $this->error('WITHDRAW_DISABLED', '当前已暂停佣金提现');
        }
        $methods = admin_setting('commission_withdraw_method', \App\Utils\Dict::WITHDRAW_METHOD_WHITELIST_DEFAULT);
        if (!is_array($methods) || !in_array($request->input('withdraw_method'), $methods, true)) {
            return $this->error('WITHDRAW_METHOD_UNSUPPORTED', '不支持该提现方式');
        }

        $amount = (int) $request->input('amount');
        $limit = (int) round((float) admin_setting('commission_withdraw_limit', 100) * 100);
        if ($amount < $limit) {
            return $this->error('WITHDRAW_AMOUNT_BELOW_LIMIT', '未达到最低提现金额', 422, ['minimum_amount' => $limit]);
        }

        $withdrawal = DB::transaction(function () use ($request, $amount, $limit) {
            $user = User::query()->lockForUpdate()->find($request->user()->id);
            if (!$user) {
                return 'missing_user';
            }

            $existing = Withdrawal::where('user_id', $user->id)
                ->where('idempotency_key', $request->input('idempotency_key'))
                ->first();
            if ($existing) {
                $samePayload = (int) $existing->amount === $amount
                    && $existing->withdraw_method === $request->input('withdraw_method')
                    && hash_equals($existing->withdraw_account, $request->input('withdraw_account'));
                return $samePayload ? $existing : 'idempotency_conflict';
            }

            $balance = (int) $user->commission_balance;
            if ($balance < $amount) {
                return 'insufficient';
            }

            $user->commission_balance = $balance - $amount;
            $user->save();
            $withdrawal = Withdrawal::create([
                'user_id' => $user->id,
                'amount' => $amount,
                'withdraw_method' => $request->input('withdraw_method'),
                'withdraw_account' => trim($request->input('withdraw_account')),
                'status' => Withdrawal::STATUS_PENDING_REVIEW,
                'idempotency_key' => $request->input('idempotency_key'),
                'created_at' => time(),
                'updated_at' => time(),
            ]);
            CommissionBalanceLog::record($user, -$amount, CommissionBalanceLog::TYPE_WITHDRAWAL, (string) $withdrawal->id, '提交提现申请，佣金暂扣');
            $this->addEvent($withdrawal, 'submitted', Withdrawal::STATUS_PENDING_REVIEW, '申请已提交', '提现申请已提交，等待审核', 'user', $user->id, [
                'minimum_amount' => $limit,
            ]);
            WithdrawalMessage::create([
                'withdrawal_id' => $withdrawal->id,
                'user_id' => $user->id,
                'sender_type' => 'system',
                'message' => sprintf('提现申请已提交，金额：%.2f，方式：%s', $amount / 100, $withdrawal->withdraw_method),
                'created_at' => time(),
            ]);
            return $withdrawal;
        });

        if ($withdrawal === 'missing_user') {
            return $this->error('WITHDRAWAL_NOT_FOUND', '用户不存在', 404);
        }
        if ($withdrawal === 'insufficient') {
            return $this->error('COMMISSION_INSUFFICIENT', '佣金余额不足', 422);
        }
        if ($withdrawal === 'idempotency_conflict') {
            return $this->error('IDEMPOTENCY_CONFLICT', '重复提交参数不一致', 409);
        }

        $user = User::find($request->user()->id);
        $data = $this->present($withdrawal);
        $data['available_commission'] = (int) ($user?->commission_balance ?? 0);
        return $this->success($data, [200, $withdrawal->wasRecentlyCreated ? '提现申请已提交' : '已返回原申请']);
    }

    public function cancel(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $result = DB::transaction(function () use ($request) {
            $withdrawal = Withdrawal::whereKey($request->integer('id'))
                ->where('user_id', $request->user()->id)->lockForUpdate()->first();
            if (!$withdrawal) return 'missing';
            if ($withdrawal->status !== Withdrawal::STATUS_PENDING_REVIEW) return 'conflict';
            $user = User::whereKey($withdrawal->user_id)->lockForUpdate()->first();
            if (!$user) return 'missing';
            $user->commission_balance = (int) $user->commission_balance + (int) $withdrawal->amount;
            $user->save();
            CommissionBalanceLog::record($user, (int) $withdrawal->amount, CommissionBalanceLog::TYPE_WITHDRAWAL_RETURN, (string) $withdrawal->id, '取消提现，佣金退回');
            $withdrawal->status = Withdrawal::STATUS_CANCELLED;
            $withdrawal->updated_at = time();
            $withdrawal->save();
            $this->addEvent($withdrawal, 'cancelled', Withdrawal::STATUS_CANCELLED, '申请已取消', '用户取消了申请，佣金已退回', 'user', $user->id);
            return ['withdrawal' => $withdrawal, 'balance' => (int) $user->commission_balance];
        });
        if ($result === 'missing') return $this->error('WITHDRAWAL_NOT_FOUND', '提现申请不存在', 404);
        if ($result === 'conflict') return $this->error('WITHDRAWAL_STATE_CONFLICT', '当前状态不能取消', 409);
        return $this->success([
            'id' => $result['withdrawal']->id,
            'status' => $result['withdrawal']->status,
            'status_text' => Withdrawal::STATUS_MAP[$result['withdrawal']->status],
            'available_commission' => $result['balance'],
            'updated_at' => (int) $result['withdrawal']->updated_at,
        ], [200, '申请已取消，佣金已退回']);
    }

    public function reply(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1', 'message' => 'required|string|max:2000']);
        $withdrawal = Withdrawal::whereKey($request->integer('id'))->where('user_id', $request->user()->id)->first();
        if (!$withdrawal) return $this->error('WITHDRAWAL_NOT_FOUND', '提现申请不存在', 404);
        if (!in_array($withdrawal->status, [Withdrawal::STATUS_PENDING_REVIEW, Withdrawal::STATUS_PENDING_PAYMENT, Withdrawal::STATUS_PAYMENT_FAILED], true)) {
            return $this->error('WITHDRAWAL_STATE_CONFLICT', '当前状态不能发送消息', 409);
        }
        $message = WithdrawalMessage::create([
            'withdrawal_id' => $withdrawal->id,
            'user_id' => $request->user()->id,
            'sender_type' => 'user',
            'message' => trim($request->input('message')),
            'created_at' => time(),
        ]);
        return $this->success($this->presentMessage($message));
    }

    private function present(Withdrawal $withdrawal): array
    {
        $status = $withdrawal->status;
        $reviewResult = match ($status) {
            Withdrawal::STATUS_PENDING_PAYMENT, Withdrawal::STATUS_PAYMENT_FAILED, Withdrawal::STATUS_PAID => 'approved',
            Withdrawal::STATUS_REJECTED => 'rejected',
            default => 'pending',
        };
        $paymentResult = match ($status) {
            Withdrawal::STATUS_PAID => 'paid',
            Withdrawal::STATUS_PAYMENT_FAILED => 'failed',
            Withdrawal::STATUS_PENDING_PAYMENT => 'pending',
            default => null,
        };
        $timeline = $withdrawal->events()->orderBy('id')->get()->map(fn (WithdrawalEvent $event) => [
            'id' => $event->id,
            'type' => $event->type,
            'status' => $event->status,
            'title' => $event->title,
            'description' => $event->description,
            'actor_type' => $event->actor_type,
            'created_at' => (int) $event->created_at,
        ])->all();
        $messages = $withdrawal->messages()->orderBy('id')->get()->map(fn (WithdrawalMessage $message) => $this->presentMessage($message))->all();

        return [
            'id' => $withdrawal->id,
            'status' => $status,
            'status_text' => Withdrawal::STATUS_MAP[$status] ?? $status,
            'amount' => (int) $withdrawal->amount,
            'currency' => admin_setting('currency', 'CNY'),
            'currency_symbol' => admin_setting('currency_symbol', '¥'),
            'withdraw_method' => $withdrawal->withdraw_method,
            'withdraw_account' => $withdrawal->withdraw_account,
            'available_commission' => (int) ($withdrawal->user?->commission_balance ?? 0),
            'created_at' => (int) $withdrawal->created_at,
            'updated_at' => (int) $withdrawal->updated_at,
            'review' => [
                'result' => $reviewResult,
                'operator_name' => $withdrawal->reviewOperator ? '管理员' : null,
                'processed_at' => $withdrawal->reviewed_at ? (int) $withdrawal->reviewed_at : null,
                'remark' => $withdrawal->review_remark,
            ],
            'payment' => [
                'result' => $paymentResult,
                'operator_name' => $withdrawal->paymentOperator ? '管理员' : null,
                'processed_at' => $withdrawal->paid_at ? (int) $withdrawal->paid_at : null,
                'reference' => $withdrawal->payment_reference,
                'remark' => $withdrawal->payment_remark,
            ],
            'actions' => [
                'can_cancel' => $status === Withdrawal::STATUS_PENDING_REVIEW,
                'can_reply' => in_array($status, [Withdrawal::STATUS_PENDING_REVIEW, Withdrawal::STATUS_PENDING_PAYMENT, Withdrawal::STATUS_PAYMENT_FAILED], true),
            ],
            'timeline' => $timeline,
            'messages' => $messages,
        ];
    }

    private function presentMessage(WithdrawalMessage $message): array
    {
        return [
            'id' => $message->id,
            'sender_type' => $message->sender_type,
            'sender_name' => $message->sender_type === 'user' ? '我' : ($message->sender_type === 'admin' ? '管理员' : '系统'),
            'message' => $message->message,
            'created_at' => (int) $message->created_at,
        ];
    }

    private function addEvent(Withdrawal $withdrawal, string $type, string $status, string $title, string $description, string $actorType, ?int $actorId = null, ?array $metadata = null): void
    {
        WithdrawalEvent::create([
            'withdrawal_id' => $withdrawal->id,
            'type' => $type,
            'status' => $status,
            'title' => $title,
            'description' => $description,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'metadata' => $metadata,
            'created_at' => time(),
        ]);
    }

    private function maskAccount(string $account): string
    {
        if (str_contains($account, '@')) {
            [$name, $domain] = explode('@', $account, 2);
            return mb_substr($name, 0, 2) . '***@' . $domain;
        }
        return mb_substr($account, 0, 2) . '***' . mb_substr($account, -2);
    }

    private function error(string $code, string $message, int $http = 422, ?array $details = null)
    {
        return $this->fail([$http, $message], null, ['code' => $code, 'details' => $details]);
    }
}
