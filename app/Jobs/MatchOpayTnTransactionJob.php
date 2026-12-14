<?php

namespace App\Jobs;

use App\Services\Payment\OpayTnPredictionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Background retry job that attempts to predictively match an eligible Payment
 * with incoming `opay_tn_transactions` when the 8s checkout window did not match yet.
 */
class MatchOpayTnTransactionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(
        public int $paymentId,
        public int $attempt = 1,
    ) {}

    public function handle(OpayTnPredictionService $service): void
    {
        $result = $service->matchPayment($this->paymentId);

        if (! $result['eligible'] || $result['all_matched']) {
            return;
        }

        if ($this->attempt === 1) {
            self::dispatch($this->paymentId, 2)->delay(now()->addSeconds(40));
        }
    }
}
