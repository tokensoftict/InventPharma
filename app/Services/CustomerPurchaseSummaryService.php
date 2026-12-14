<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Invoice;
use Carbon\Carbon;

/**
 * Calculates how much a customer has spent within a date window.
 *
 * PSGDC holds every purchase of a customer: in-store invoices and online
 * (mystore) orders, which are converted into invoices with `onliner_order_id`.
 * It is therefore the source of truth for spend-based rules such as
 * OrderBased coupons in mystore.
 */
class CustomerPurchaseSummaryService
{
    /** Walk-in / anonymous customer; never has a meaningful purchase history. */
    public const WALK_IN_CUSTOMER_ID = 1;

    /** Invoice column summed as the customer's spend (goods value, excluding payments/credits). */
    public const AMOUNT_COLUMN = 'sub_total';

    /**
     * Invoice statuses that represent a completed sale. Matches the statuses
     * used by InvoiceObserver for loyalty points and mystore sync.
     *
     * @return int[]
     */
    public function eligibleStatusIds(): array
    {
        return array_values(array_filter([
            status('Paid'),
            status('Complete'),
            status('Dispatched'),
        ]));
    }

    /**
     * Resolve a customer by PSGDC id, falling back to phone number.
     */
    public function resolveCustomer(?int $customerId, ?string $phoneNumber): ?Customer
    {
        if (!empty($customerId) && $customerId !== self::WALK_IN_CUSTOMER_ID) {
            $customer = Customer::query()->find($customerId);
            if ($customer) {
                return $customer;
            }
        }

        $phone = trim((string) $phoneNumber);
        if ($phone === '') {
            return null;
        }

        return Customer::query()
            ->where('id', '!=', self::WALK_IN_CUSTOMER_ID)
            ->where('phone_number', $phone)
            ->orderBy('id')
            ->first();
    }

    /**
     * @param Customer $customer
     * @param Carbon $from Inclusive (whole day)
     * @param Carbon $to Inclusive (whole day)
     * @param string[] $departments Optional `in_department` filter (e.g. wholesales, bulksales, retail)
     * @return array{customer_id:int, from_date:string, to_date:string, total:float, in_store_total:float, online_total:float, invoice_count:int}
     */
    public function summarize(Customer $customer, Carbon $from, Carbon $to, array $departments = []): array
    {
        $fromDate = $from->copy()->startOfDay();
        $toDate = $to->copy()->endOfDay();

        $empty = [
            'customer_id' => (int) $customer->id,
            'from_date' => $fromDate->toDateString(),
            'to_date' => $toDate->toDateString(),
            'total' => 0.0,
            'in_store_total' => 0.0,
            'online_total' => 0.0,
            'invoice_count' => 0,
        ];

        $statusIds = $this->eligibleStatusIds();
        if ((int) $customer->id === self::WALK_IN_CUSTOMER_ID || empty($statusIds)) {
            return $empty;
        }

        $departments = array_values(array_filter(array_map(
            fn ($d) => strtolower(trim((string) $d)),
            $departments
        )));

        $amount = self::AMOUNT_COLUMN;

        $row = Invoice::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status_id', $statusIds)
            ->whereBetween('invoice_date', [$fromDate->toDateString(), $toDate->toDateString()])
            ->where(function ($q) {
                $q->whereNull('is_stock_exchange')->orWhere('is_stock_exchange', false);
            })
            ->where(function ($q) {
                $q->whereNull('invoice_type')->orWhere('invoice_type', '!=', 'stock_exchange');
            })
            ->when(!empty($departments), fn ($q) => $q->whereIn('in_department', $departments))
            ->selectRaw("COALESCE(SUM({$amount}), 0) as total")
            ->selectRaw("COALESCE(SUM(CASE WHEN onliner_order_id IS NULL THEN {$amount} ELSE 0 END), 0) as in_store_total")
            ->selectRaw("COALESCE(SUM(CASE WHEN onliner_order_id IS NOT NULL THEN {$amount} ELSE 0 END), 0) as online_total")
            ->selectRaw('COUNT(*) as invoice_count')
            ->toBase()
            ->first();

        if (!$row) {
            return $empty;
        }

        return array_merge($empty, [
            'total' => round((float) $row->total, 2),
            'in_store_total' => round((float) $row->in_store_total, 2),
            'online_total' => round((float) $row->online_total, 2),
            'invoice_count' => (int) $row->invoice_count,
        ]);
    }
}
