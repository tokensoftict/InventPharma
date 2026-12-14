<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyReconciliationItem extends Model
{
    protected $table = 'daily_reconciliation_items';

    protected $casts = [
        'daily_reconciliation_id' => 'int',
        'user_id' => 'int',
        'pos_terminal_id' => 'int',
        'bank_account_id' => 'int',
        'expected_amount' => 'float',
        'actual_amount' => 'float',
        'difference' => 'float',
    ];

    protected $fillable = [
        'daily_reconciliation_id',
        'account_type',
        'account_key',
        'account_label',
        'user_id',
        'pos_terminal_id',
        'bank_account_id',
        'expected_amount',
        'actual_amount',
        'difference',
        'notes',
    ];

    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(DailyReconciliation::class, 'daily_reconciliation_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function posTerminal(): BelongsTo
    {
        return $this->belongsTo(OpayPosTerminal::class, 'pos_terminal_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }
}
