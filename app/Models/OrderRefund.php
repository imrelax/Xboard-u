<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderRefund extends Model
{
    protected $table = 'v2_order_refunds';

    protected $guarded = ['id'];

    protected $casts = [
        'balance_amount' => 'integer',
        'channel_amount' => 'integer',
        'refunded_at' => 'integer',
        'restored_entitlement' => 'array',
        'manual_review' => 'array',
    ];
}
