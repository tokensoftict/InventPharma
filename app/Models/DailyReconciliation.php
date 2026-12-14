<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DailyReconciliation extends Model
{
    protected $table = 'daily_reconciliations';

    protected $casts = [
        'reconciliation_date' => 'date',
        'cashier_id' => 'int',
        'scope_cashier_key' => 'int',
        'reconciled_by' => 'int',
        'reconciled_at' => 'datetime',
    ];

    protected $fillable = [
        'reconciliation_date',
        'department',
        'cashier_id',
        'scope_cashier_key',
        'status',
        'notes',
        'reconciled_by',
        'reconciled_at',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(DailyReconciliationItem::class, 'daily_reconciliation_id');
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function reconciledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }
}
