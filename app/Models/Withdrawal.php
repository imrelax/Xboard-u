<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Withdrawal extends Model
{
    protected $table = 'v2_withdrawal';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'reviewed_at' => 'timestamp',
        'paid_at' => 'timestamp',
    ];

    public const STATUS_PENDING_REVIEW = 'pending_review';
    public const STATUS_PENDING_PAYMENT = 'pending_payment';
    public const STATUS_PAYMENT_FAILED = 'payment_failed';
    public const STATUS_PAID = 'paid';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_MAP = [
        self::STATUS_PENDING_REVIEW => '待审核',
        self::STATUS_PENDING_PAYMENT => '审核通过，待打款',
        self::STATUS_PAYMENT_FAILED => '打款失败',
        self::STATUS_PAID => '已打款',
        self::STATUS_REJECTED => '审核拒绝',
        self::STATUS_CANCELLED => '已取消',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reviewOperator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'review_operator_id');
    }

    public function paymentOperator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_operator_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WithdrawalMessage::class, 'withdrawal_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(WithdrawalEvent::class, 'withdrawal_id');
    }
}
