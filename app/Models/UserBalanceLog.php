<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserBalanceLog extends Model
{
    protected $table = 'v2_user_balance_log';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
    ];

    public const TYPE_RECHARGE = 'recharge';
    public const TYPE_PAYMENT = 'payment';
    public const TYPE_REFUND = 'refund';
    public const TYPE_GIFT_CARD = 'gift_card';
    public const TYPE_ADMIN_ADJUSTMENT = 'admin_adjustment';
    public const TYPE_COMMISSION_TRANSFER = 'commission_transfer';
    public const TYPE_OTHER = 'other';

    public static function record(User $user, int $amount, string $type = self::TYPE_OTHER, ?string $orderNo = null): ?self
    {
        if ($amount === 0) {
            return null;
        }

        $request = app()->bound('request') ? app('request') : null;

        return self::create([
            'user_id' => $user->id,
            'amount' => $amount,
            'balance_after' => (int) $user->balance,
            'order_no' => $orderNo,
            'type' => $type,
            'source_ip' => $request?->ip(),
            'source_location' => null,
            'user_agent' => $request?->userAgent(),
            'created_at' => time(),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}
