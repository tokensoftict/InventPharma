<?php

namespace App\Services\Online;

use App\Enums\KafkaAction;
use App\Models\OpayPaymentLog;
use App\Models\OpayPosTerminal;
use App\Models\OpayTnTransaction;
use App\Services\Payment\OpayTnPredictionService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Consumes polled OPay TN transaction events forwarded from `mystore` over Kafka
 * and persists them idempotently into `opay_tn_transactions`, preserving both
 * `pos_id` and the assigned `user_id` snapshot at ingest time.
 */
class ProcessOpayTnTransactionService
{
    public static function handle(array $body): ?OpayTnTransaction
    {
        if (($body['action'] ?? null) !== KafkaAction::OPAY_TN_TRANSACTION) {
            return null;
        }

        $tx = is_array($body['transaction'] ?? null) ? $body['transaction'] : [];
        $rawPayload = is_array($tx['raw_payload'] ?? null) ? $tx['raw_payload'] : $tx;

        $payNo = self::stringOrNull($tx['pay_no'] ?? ($rawPayload['payNo'] ?? null));
        if ($payNo === null) {
            return null;
        }

        $outOrderNo = self::stringOrNull($tx['out_order_no'] ?? ($rawPayload['outOrderNo'] ?? null));
        $orderNo = self::stringOrNull($tx['order_no'] ?? ($rawPayload['orderNo'] ?? null));
        $sn = self::stringOrNull($tx['sn'] ?? ($rawPayload['sn'] ?? null));
        $tn = self::stringOrNull($tx['tn'] ?? ($rawPayload['tn'] ?? null));

        $posTerminal = self::resolvePosTerminal(
            isset($tx['pos_local_id']) && is_numeric($tx['pos_local_id']) ? (int) $tx['pos_local_id'] : null,
            $sn,
            $tn,
        );

        // Snapshot user_id from the Kafka payload or POS at ingest time, and never overwrite
        // an existing transaction's user_id on replay if the POS was reassigned later.
        $existing = OpayTnTransaction::query()->where('pay_no', $payNo)->first();
        $snapshotUserId = $existing?->user_id
            ?? (isset($tx['local_user_id']) && is_numeric($tx['local_user_id']) ? (int) $tx['local_user_id'] : null)
            ?? $posTerminal?->user_id;

        $linkedLog = self::findMatchingPaymentLog($outOrderNo, $orderNo, $payNo);

        $attributes = [
            'mystore_tn_transaction_id' => isset($tx['mystore_tn_transaction_id']) && is_numeric($tx['mystore_tn_transaction_id'])
                ? (int) $tx['mystore_tn_transaction_id']
                : null,
            'pos_id' => $existing?->pos_id ?? $posTerminal?->id,
            'user_id' => $snapshotUserId,
            'opay_payment_log_id' => $linkedLog?->id,
            'invoice_id' => $linkedLog?->invoice_id,
            'order_no' => $orderNo,
            'out_order_no' => $outOrderNo,
            'head_merchant_id' => self::stringOrNull($tx['head_merchant_id'] ?? ($rawPayload['headMerchantId'] ?? null)),
            'merchant_id' => self::stringOrNull($tx['merchant_id'] ?? ($rawPayload['merchantId'] ?? null)),
            'sn' => $sn,
            'tn' => $tn,
            'status' => self::stringOrNull($tx['status'] ?? ($rawPayload['status'] ?? null)) ?? 'SUCCESS',
            'amount' => self::decimalOrNull($tx['amount'] ?? ($rawPayload['amount'] ?? null)),
            'currency' => self::stringOrNull($tx['currency'] ?? ($rawPayload['currency'] ?? null)) ?? 'NGN',
            'sender_name' => self::stringOrNull($tx['sender_name'] ?? ($rawPayload['senderName'] ?? null)),
            'sender_bank' => self::stringOrNull($tx['sender_bank'] ?? ($rawPayload['senderBank'] ?? null)),
            'sender_account' => self::stringOrNull($tx['sender_account'] ?? ($rawPayload['senderAccount'] ?? null)),
            'recipient_name' => self::stringOrNull($tx['recipient_name'] ?? ($rawPayload['recipientName'] ?? null)),
            'receipt_bank' => self::stringOrNull($tx['receipt_bank'] ?? ($rawPayload['receiptBank'] ?? null)),
            'receipt_account' => self::stringOrNull($tx['receipt_account'] ?? ($rawPayload['receiptAccount'] ?? null)),
            'remark' => self::stringOrNull($tx['remark'] ?? ($rawPayload['remark'] ?? null)),
            'transaction_time' => self::stringOrNull($tx['transaction_time'] ?? ($rawPayload['transactionTime'] ?? null)),
            'completed_time' => self::stringOrNull($tx['completed_time'] ?? ($rawPayload['completedTime'] ?? null)),
            'rrn' => self::stringOrNull($tx['rrn'] ?? ($rawPayload['rrn'] ?? null)),
            'raw_payload' => $rawPayload,
        ];

        $tnRecord = OpayTnTransaction::updateOrCreate(
            ['pay_no' => $payNo],
            $attributes,
        );

        try {
            app(OpayTnPredictionService::class)->matchTnTransaction($tnRecord);
        } catch (Throwable $e) {
            Log::warning('OPay TN predictive match failed during Kafka ingest', [
                'pay_no' => $payNo,
                'error' => $e->getMessage(),
            ]);
        }

        return $tnRecord;
    }

    private static function resolvePosTerminal(?int $posLocalId, ?string $sn, ?string $tn): ?OpayPosTerminal
    {
        if (! Schema::hasTable('opay_pos_terminals')) {
            return null;
        }

        if ($posLocalId !== null) {
            $byId = OpayPosTerminal::query()->find($posLocalId);
            if ($byId) {
                return $byId;
            }
        }

        if ($sn !== null) {
            $bySn = OpayPosTerminal::query()->where('sn', $sn)->first();
            if ($bySn) {
                return $bySn;
            }
        }

        if ($tn !== null) {
            return OpayPosTerminal::query()->where('tn', $tn)->first();
        }

        return null;
    }

    private static function findMatchingPaymentLog(?string $outOrderNo, ?string $orderNo, ?string $payNo): ?OpayPaymentLog
    {
        $candidates = array_values(array_unique(array_filter([$outOrderNo, $orderNo, $payNo])));
        if ($candidates === [] || ! Schema::hasTable('opay_payment_logs')) {
            return null;
        }

        try {
            return OpayPaymentLog::query()
                ->where(function ($query) use ($candidates): void {
                    $query->whereIn('order_no', $candidates)
                        ->orWhereIn('order_number', $candidates)
                        ->orWhereIn('transaction_number', $candidates);
                })
                ->latest('id')
                ->first();
        } catch (Throwable $e) {
            Log::warning('[ProcessOpayTnTransactionService] Failed looking up matching OpayPaymentLog: ' . $e->getMessage());

            return null;
        }
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    private static function decimalOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }
}
