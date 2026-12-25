<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WithdrawalMessage extends Model
{
    protected $table = 'v2_withdrawal_message';
    public $timestamps = false;
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = ['created_at' => 'timestamp'];

    public function withdrawal(): BelongsTo
    {
        return $this->belongsTo(Withdrawal::class, 'withdrawal_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
