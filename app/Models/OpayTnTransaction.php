<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpayTnTransaction extends Model
{
    protected $table = 'opay_tn_transactions';

    protected $casts = [
        'mystore_tn_transaction_id' => 'int',
        'pos_id' => 'int',
        'user_id' => 'int',
        'opay_payment_log_id' => 'int',
        'invoice_id' => 'int',
        'matched_payment_method_item_id' => 'int',
        'matched_payment_id' => 'int',
        'matched_invoice_id' => 'int',
        'matched_at' => 'datetime',
        'amount' => 'float',
        'raw_payload' => 'array',
    ];

    protected $fillable = [
        'mystore_tn_transaction_id',
        'pos_id',
        'user_id',
        'opay_payment_log_id',
        'invoice_id',
        'matched_payment_method_item_id',
        'matched_payment_id',
        'matched_invoice_type',
        'matched_invoice_id',
        'match_confidence',
        'match_reason',
        'matched_at',
        'pay_no',
        'order_no',
        'out_order_no',
        'head_merchant_id',
        'merchant_id',
        'sn',
        'tn',
        'status',
        'amount',
        'currency',
        'sender_name',
        'sender_bank',
        'sender_account',
        'recipient_name',
        'receipt_bank',
        'receipt_account',
        'remark',
        'transaction_time',
        'completed_time',
        'rrn',
        'raw_payload',
    ];

    public function posTerminal(): BelongsTo
    {
        return $this->belongsTo(OpayPosTerminal::class, 'pos_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function opayPaymentLog(): BelongsTo
    {
        return $this->belongsTo(OpayPaymentLog::class, 'opay_payment_log_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }
}
