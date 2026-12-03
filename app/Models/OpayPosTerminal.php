<?php

namespace App\Models;

use App\Enums\KafkaAction;
use App\Enums\KafkaTopics;
use App\Jobs\PushDataServer;
use App\Traits\ModelFilterTraits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class OpayPosTerminal extends Model
{
    use ModelFilterTraits;

    protected $table = 'opay_pos_terminals';

    protected $casts = [
        'user_id' => 'int',
        'status' => 'bool',
    ];

    protected $fillable = [
        'name',
        'merchant_id',
        'sn',
        'tn',
        'user_id',
        'status',
        'notes',
    ];

    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw new LogicException('OPay POS terminals cannot be deleted because they are linked to transactions. Disable the terminal instead.');
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(OpayTnTransaction::class, 'pos_id');
    }

    public function getBulkPushData(): array
    {
        $this->loadMissing('user');

        return [
            'local_id' => $this->id,
            'name' => $this->name,
            'merchant_id' => $this->merchant_id,
            'sn' => $this->sn,
            'tn' => $this->tn,
            'status' => $this->status ? 1 : 0,
            'local_user_id' => $this->user_id,
            'user_name' => $this->user?->name,
            'notes' => $this->notes,
        ];
    }

    public function newonlinePush(): void
    {
        dispatch(new PushDataServer([
            'KAFKA_ACTION' => KafkaAction::CREATE_OPAY_POS,
            'KAFKA_TOPICS' => KafkaTopics::GENERAL,
            'action' => 'new',
            'table' => 'opay_pos_terminals',
            'data' => $this->getBulkPushData(),
        ]));
    }

    public function updateonlinePush(): void
    {
        dispatch(new PushDataServer([
            'KAFKA_ACTION' => KafkaAction::UPDATE_OPAY_POS,
            'KAFKA_TOPICS' => KafkaTopics::GENERAL,
            'action' => 'update',
            'table' => 'opay_pos_terminals',
            'data' => $this->getBulkPushData(),
        ]));
    }
}
