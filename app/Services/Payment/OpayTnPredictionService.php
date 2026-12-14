<?php

namespace App\Services\Payment;

use App\Models\Creditpaymentlog;
use App\Models\Invoice;
use App\Models\OpayPosTerminal;
use App\Models\OpayTnTransaction;
use App\Models\Payment;
use App\Models\Paymentmethoditem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Predictively links `opay_tn_transactions` rows to `paymentmethoditems`
 * (for Invoice and Creditpaymentlog payments) without MySQL foreign keys.
 *
 * Matching only runs when:
 *  1. The cashier has an active assigned `OpayPosTerminal`.
 *  2. The payment item method is Transfer (2), POS (3), or OPay POS (9),
 *     including items created via Split Payment (6).
 */
class OpayTnPredictionService
{
    public const ELIGIBLE_PAYMENT_METHOD_IDS = [2, 3, 9];

    public const MATCH_WINDOW_SECONDS = 300;

    private const SUCCESS_STATUSES = ['SUCCESS', 'SUCCESSFUL', 'COMPLETED'];

    public function schemaReady(): bool
    {
        return Schema::hasTable('opay_tn_transactions')
            && Schema::hasColumn('opay_tn_transactions', 'matched_payment_method_item_id')
            && Schema::hasTable('opay_pos_terminals')
            && Schema::hasTable('paymentmethoditems');
    }

    public function cashierHasActivePos(?int $userId): bool
    {
        if (! $userId || $userId <= 0 || ! Schema::hasTable('opay_pos_terminals')) {
            return false;
        }

        return OpayPosTerminal::query()
            ->where('user_id', $userId)
            ->where('status', true)
            ->exists();
    }

    public function isPaymentEligibleForPrediction(Payment $payment): bool
    {
        if (! $this->schemaReady()) {
            return false;
        }

        $cashierId = $payment->user_id ? (int) $payment->user_id : 0;
        if (! $this->cashierHasActivePos($cashierId)) {
            return false;
        }

        if (! in_array($payment->invoice_type, [Invoice::class, Creditpaymentlog::class], true)) {
            return false;
        }

        return $payment->paymentmethoditems()
            ->whereIn('paymentmethod_id', self::ELIGIBLE_PAYMENT_METHOD_IDS)
            ->where('amount', '>', 0)
            ->exists();
    }

    /**
     * Try to match all eligible items belonging to a Payment.
     *
     * @return array{
     *   eligible: bool,
     *   all_matched: bool,
     *   matched_count: int,
     *   total_eligible: int,
     * }
     */
    public function matchPayment(int $paymentId): array
    {
        if (! $this->schemaReady()) {
            return [
                'eligible' => false,
                'all_matched' => false,
                'matched_count' => 0,
                'total_eligible' => 0,
            ];
        }

        $payment = Payment::query()->find($paymentId);
        if (! $payment || ! in_array($payment->invoice_type, [Invoice::class, Creditpaymentlog::class], true)) {
            return [
                'eligible' => false,
                'all_matched' => false,
                'matched_count' => 0,
                'total_eligible' => 0,
            ];
        }

        $cashierId = $payment->user_id ? (int) $payment->user_id : 0;
        if (! $this->cashierHasActivePos($cashierId)) {
            return [
                'eligible' => false,
                'all_matched' => false,
                'matched_count' => 0,
                'total_eligible' => 0,
            ];
        }

        $items = $payment->paymentmethoditems()
            ->whereIn('paymentmethod_id', self::ELIGIBLE_PAYMENT_METHOD_IDS)
            ->where('amount', '>', 0)
            ->get();

        $totalEligible = $items->count();
        if ($totalEligible === 0) {
            return [
                'eligible' => false,
                'all_matched' => false,
                'matched_count' => 0,
                'total_eligible' => 0,
            ];
        }

        $matchedCount = 0;
        foreach ($items as $item) {
            if ($this->matchPaymentMethodItem($item) !== null) {
                $matchedCount++;
            }
        }

        return [
            'eligible' => true,
            'all_matched' => $matchedCount === $totalEligible,
            'matched_count' => $matchedCount,
            'total_eligible' => $totalEligible,
        ];
    }

    /**
     * Forward match: given an eligible Paymentmethoditem, find and claim the
     * closest unclaimed OpayTnTransaction for the same cashier and exact amount.
     */
    public function matchPaymentMethodItem(Paymentmethoditem $item): ?OpayTnTransaction
    {
        if (! $this->schemaReady()) {
            return null;
        }

        if (! in_array((int) $item->paymentmethod_id, self::ELIGIBLE_PAYMENT_METHOD_IDS, true)) {
            return null;
        }

        if (! in_array($item->invoice_type, [Invoice::class, Creditpaymentlog::class], true)) {
            return null;
        }

        $amount = round((float) $item->amount, 2);
        $cashierId = $item->user_id ? (int) $item->user_id : 0;
        if ($amount <= 0 || $cashierId <= 0 || ! $this->cashierHasActivePos($cashierId)) {
            return null;
        }

        $already = OpayTnTransaction::query()
            ->where('matched_payment_method_item_id', $item->id)
            ->first();
        if ($already) {
            return $already;
        }

        $itemTime = $item->created_at instanceof Carbon
            ? $item->created_at->copy()
            : ($item->created_at ? Carbon::parse($item->created_at) : now());

        $candidates = OpayTnTransaction::query()
            ->whereNull('matched_payment_method_item_id')
            ->where('user_id', $cashierId)
            ->where('amount', $amount)
            ->where(function ($q): void {
                $q->whereNull('status')
                    ->orWhereIn(DB::raw('UPPER(status)'), self::SUCCESS_STATUSES);
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $bestTx = null;
        $bestDelta = null;

        foreach ($candidates as $tx) {
            $txTime = $this->parseTxTimestamp($tx);
            if (! $txTime) {
                continue;
            }
            $delta = abs($txTime->diffInSeconds($itemTime));
            if ($delta > self::MATCH_WINDOW_SECONDS) {
                continue;
            }
            if ($bestDelta === null || $delta < $bestDelta) {
                $bestDelta = $delta;
                $bestTx = $tx;
            }
        }

        if (! $bestTx || $bestDelta === null) {
            return null;
        }

        return $this->claimMatch($bestTx->id, $item, $bestDelta);
    }

    /**
     * Reverse match: when a new OPay TN transaction arrives via Kafka, check
     * recent unclaimed eligible Paymentmethoditems for that cashier + amount.
     */
    public function matchTnTransaction(OpayTnTransaction $tx): ?Paymentmethoditem
    {
        if (! $this->schemaReady() || $tx->matched_payment_method_item_id !== null) {
            return null;
        }

        $cashierId = $tx->user_id ? (int) $tx->user_id : 0;
        $amount = round((float) $tx->amount, 2);
        if ($cashierId <= 0 || $amount <= 0 || ! $this->cashierHasActivePos($cashierId)) {
            return null;
        }

        $statusUpper = strtoupper(trim((string) ($tx->status ?? 'SUCCESS')));
        if ($statusUpper !== '' && ! in_array($statusUpper, self::SUCCESS_STATUSES, true)) {
            return null;
        }

        $txTime = $this->parseTxTimestamp($tx);
        if (! $txTime) {
            return null;
        }

        $windowStart = $txTime->copy()->subSeconds(self::MATCH_WINDOW_SECONDS);
        $windowEnd = $txTime->copy()->addSeconds(self::MATCH_WINDOW_SECONDS);

        $alreadyMatchedItemIds = OpayTnTransaction::query()
            ->whereNotNull('matched_payment_method_item_id')
            ->pluck('matched_payment_method_item_id')
            ->all();

        $candidates = Paymentmethoditem::query()
            ->where('user_id', $cashierId)
            ->whereIn('paymentmethod_id', self::ELIGIBLE_PAYMENT_METHOD_IDS)
            ->whereIn('invoice_type', [Invoice::class, Creditpaymentlog::class])
            ->where('amount', $amount)
            ->whereBetween('created_at', [$windowStart, $windowEnd])
            ->when($alreadyMatchedItemIds !== [], function ($q) use ($alreadyMatchedItemIds): void {
                $q->whereNotIn('id', $alreadyMatchedItemIds);
            })
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $bestItem = null;
        $bestDelta = null;

        foreach ($candidates as $item) {
            $itemTime = $item->created_at instanceof Carbon
                ? $item->created_at->copy()
                : ($item->created_at ? Carbon::parse($item->created_at) : now());
            $delta = abs($txTime->diffInSeconds($itemTime));
            if ($bestDelta === null || $delta < $bestDelta) {
                $bestDelta = $delta;
                $bestItem = $item;
            }
        }

        if (! $bestItem || $bestDelta === null) {
            return null;
        }

        $claimed = $this->claimMatch($tx->id, $bestItem, $bestDelta);

        return $claimed ? $bestItem : null;
    }

    private function claimMatch(int $txId, Paymentmethoditem $item, int $deltaSeconds): ?OpayTnTransaction
    {
        $confidence = $deltaSeconds <= 60 ? 'high' : 'medium';
        $reason = sprintf(
            'Cashier #%d + exact amount %s (%ds delta)',
            (int) $item->user_id,
            number_format((float) $item->amount, 2, '.', ''),
            $deltaSeconds
        );

        return DB::transaction(function () use ($txId, $item, $confidence, $reason): ?OpayTnTransaction {
            $itemAlreadyClaimed = OpayTnTransaction::query()
                ->where('matched_payment_method_item_id', $item->id)
                ->exists();
            if ($itemAlreadyClaimed) {
                return null;
            }

            $updated = OpayTnTransaction::query()
                ->where('id', $txId)
                ->whereNull('matched_payment_method_item_id')
                ->update([
                    'matched_payment_method_item_id' => $item->id,
                    'matched_payment_id' => $item->payment_id,
                    'matched_invoice_type' => $item->invoice_type,
                    'matched_invoice_id' => $item->invoice_id,
                    'match_confidence' => $confidence,
                    'match_reason' => $reason,
                    'matched_at' => now(),
                ]);

            if ($updated === 0) {
                return null;
            }

            return OpayTnTransaction::query()->find($txId);
        });
    }

    private function parseTxTimestamp(OpayTnTransaction $tx): ?Carbon
    {
        $raw = $tx->completed_time ?: $tx->transaction_time;
        if (is_string($raw) && trim($raw) !== '') {
            $trimmed = trim($raw);
            if (is_numeric($trimmed)) {
                $num = (int) $trimmed;
                if ($num > 1000000000000) {
                    $num = (int) floor($num / 1000);
                }

                return Carbon::createFromTimestamp($num);
            }
            try {
                return Carbon::parse($trimmed);
            } catch (Throwable) {
                // Fall back to created_at below.
            }
        }

        return $tx->created_at instanceof Carbon
            ? $tx->created_at->copy()
            : ($tx->created_at ? Carbon::parse($tx->created_at) : now());
    }
}
