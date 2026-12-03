<?php

namespace App\Console\Commands;

use App\Enums\KafkaAction;
use App\Enums\KafkaTopics;
use App\Jobs\PushDataServerNoQueue;
use App\Models\OpayPosTerminal;
use Illuminate\Console\Command;

class SyncOpayPosToKafka extends Command
{
    protected $signature = 'app:sync-opay-pos';

    protected $description = 'Sync all OPay POS terminals to mystore via Kafka';

    public function handle(): int
    {
        $this->info('Starting OPay POS terminal synchronization...');
        $count = 0;

        OpayPosTerminal::query()->with('user')->chunk(100, function ($terminals) use (&$count): void {
            foreach ($terminals as $terminal) {
                dispatch(new PushDataServerNoQueue([
                    'KAFKA_ACTION' => KafkaAction::UPDATE_OPAY_POS,
                    'KAFKA_TOPICS' => KafkaTopics::GENERAL,
                    'action' => 'update',
                    'table' => 'opay_pos_terminals',
                    'data' => $terminal->getBulkPushData(),
                ]));
                $count++;
            }
        });

        $this->info("Synced {$count} OPay POS terminal(s).");

        return self::SUCCESS;
    }
}
