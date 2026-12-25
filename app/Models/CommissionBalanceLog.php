<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionBalanceLog extends Model
{
    protected $table = 'v2_commission_balance_log';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['created_at' => 'timestamp'];

    public const TYPE_EARNING = 'earning';
    public const TYPE_TRANSFER = 'transfer';
    public const TYPE_WITHDRAWAL = 'withdrawal';
    public const TYPE_WITHDRAWAL_RETURN = 'withdrawal_return';
    public const TYPE_ADMIN_ADJUSTMENT = 'admin_adjustment';

    public static function record(User $user, int $amount, string $type, ?string $reference = null, ?string $description = null): ?self
    {
        if ($amount === 0) return null;

        return self::create([
            'user_id' => $user->id,
            'amount' => $amount,
            'balance_after' => (int) $user->commission_balance,
            'type' => $type,
            'reference' => $reference,
            'description' => $description,
            'created_at' => time(),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
