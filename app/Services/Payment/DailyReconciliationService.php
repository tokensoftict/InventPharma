<?php

namespace App\Services\Payment;

use App\Models\BankAccount;
use App\Models\Creditpaymentlog;
use App\Models\Customer;
use App\Models\DailyReconciliation;
use App\Models\DailyReconciliationItem;
use App\Models\Invoice;
use App\Models\InvoiceReturn;
use App\Models\OpayPosTerminal;
use App\Models\Paymentmethoditem;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

class DailyReconciliationService
{
    public const DEPARTMENT_ALL = 'all';
    public const DEPARTMENT_WHOLESALE = 'wholesale';
    public const DEPARTMENT_RETAIL = 'retail';

    public const PM_CASH = 1;
    public const PM_TRANSFER = 2;
    public const PM_POS = 3;
    public const PM_CREDIT = 4;
    public const PM_DEPOSIT = 5;
    public const PM_CHEQUE = 8;
    public const PM_OPAY_POS = 9;

    /**
     * Build the full daily payment reconciliation dataset for the given filters.
     *
     * @return array{
     *   date: string,
     *   department: string,
     *   cashier_id: int|null,
     *   bank_accounts: array<int, array{key: string, id: int|null, label: string}>,
     *   has_unassigned_bank: bool,
     *   rows: array<int, array<string, mixed>>,
     *   totals: array<string, mixed>,
     *   accounts: array<int, array<string, mixed>>,
     *   reconciliation: DailyReconciliation|null,
     * }
     */
    public function buildReport(string $date, string $department = self::DEPARTMENT_ALL, ?int $cashierId = null): array
    {
        $department = $this->normalizeDepartmentFilter($department);
        $bankAccounts = $this->loadBankAccounts();
        $bankKeys = array_column($bankAccounts, 'key');

        $customers = [];
        $cashierCash = [];
        $cashierPos = [];
        $bankTotals = array_fill_keys($bankKeys, ['in' => 0.0, 'out' => 0.0]);
        $unassignedBank = ['in' => 0.0, 'out' => 0.0];
        $chequeTotal = 0.0;
        $hasUnassignedBank = false;

        // ── 1. Invoice Payments & Credit Repayments from paymentmethoditems ──
        $paymentItems = $this->queryPaymentMethodItems($date, $department, $cashierId);

        foreach ($paymentItems as $item) {
            $pmId = (int) $item->paymentmethod_id;
            $amount = round((float) $item->amount, 2);
            if ($amount <= 0) {
                continue;
            }

            // Credit (4) and Deposit (5) are not cash/POS/cheque/transfer collections.
            if (in_array($pmId, [self::PM_CREDIT, self::PM_DEPOSIT], true)) {
                continue;
            }

            $isCreditPayment = $item->invoice_type === Creditpaymentlog::class;
            $section = $isCreditPayment ? 'credit_payment' : 'invoice';

            $custId = (int) ($item->customer_id ?: 0);
            $this->ensureCustomerBucket($customers, $custId, $item->customer_name, $bankKeys);

            $userId = $item->user_id ? (int) $item->user_id : 0;

            if ($pmId === self::PM_CASH) {
                $customers[$custId][$section]['cash'] += $amount;
                $cashierCash[$userId]['in'] = ($cashierCash[$userId]['in'] ?? 0.0) + $amount;
            } elseif (in_array($pmId, [self::PM_POS, self::PM_OPAY_POS], true)) {
                $bankId = $this->resolveBankAccountId($item->bank_account_id, $item->payment_info);
                $bankKey = $this->bankKey($bankId, $bankTotals);
                if ($bankKey === 'unassigned') {
                    $hasUnassignedBank = true;
                }
                $customers[$custId][$section]['pos'][$bankKey] =
                    ($customers[$custId][$section]['pos'][$bankKey] ?? 0.0) + $amount;
                $cashierPos[$userId] = ($cashierPos[$userId] ?? 0.0) + $amount;
            } elseif ($pmId === self::PM_CHEQUE && ! $isCreditPayment) {
                $customers[$custId]['invoice']['cheque'] += $amount;
                $chequeTotal += $amount;
            } elseif ($pmId === self::PM_TRANSFER) {
                $bankId = $this->resolveBankAccountId($item->bank_account_id, $item->payment_info);
                $bankKey = $this->bankKey($bankId, $bankTotals);
                if ($bankKey === 'unassigned') {
                    $hasUnassignedBank = true;
                    $unassignedBank['in'] += $amount;
                } else {
                    $bankTotals[$bankKey]['in'] += $amount;
                }
                $customers[$custId][$section]['transfers'][$bankKey] =
                    ($customers[$custId][$section]['transfers'][$bankKey] ?? 0.0) + $amount;
            }
        }

        // ── 2. New Credit Sales (always wholesales) ──────────────────────────
        if ($department !== self::DEPARTMENT_RETAIL) {
            $creditSales = $this->queryCreditSales($date, $cashierId);
            foreach ($creditSales as $sale) {
                $amount = round(abs((float) $sale->amount), 2);
                if ($amount <= 0) {
                    continue;
                }
                $custId = (int) ($sale->customer_id ?: 0);
                $this->ensureCustomerBucket($customers, $custId, $sale->customer_name, $bankKeys);
                $customers[$custId]['credit'] += $amount;
            }
        }

        // ── 3. Customer Refunds (existing invoice_returns records) ───────────
        $refunds = $this->queryRefunds($date, $department, $cashierId);
        foreach ($refunds as $refund) {
            $amount = round((float) $refund->refund_amount, 2);
            if ($amount <= 0) {
                continue;
            }

            $methodUpper = strtoupper(trim((string) $refund->refund_payment_method));
            $pmId = (int) ($refund->paymentmethod_id ?? 0);

            // Credit Balance refunds do not pay out cash or bank funds.
            if ($pmId === self::PM_CREDIT || in_array($methodUpper, ['CREDIT', 'CREDIT BALANCE'], true)) {
                continue;
            }

            $custId = (int) ($refund->customer_id ?: 0);
            $this->ensureCustomerBucket($customers, $custId, $refund->customer_name, $bankKeys);
            $userId = $refund->processed_by ? (int) $refund->processed_by : 0;

            if ($pmId === self::PM_CASH || $methodUpper === InvoiceReturn::METHOD_CASH) {
                $customers[$custId]['refund']['cash'] += $amount;
                $cashierCash[$userId]['out'] = ($cashierCash[$userId]['out'] ?? 0.0) + $amount;
            } elseif ($pmId === self::PM_TRANSFER || $methodUpper === InvoiceReturn::METHOD_TRANSFER) {
                $bankId = $refund->bank_account_id ? (int) $refund->bank_account_id : null;
                $bankKey = $this->bankKey($bankId, $bankTotals);
                if ($bankKey === 'unassigned') {
                    $hasUnassignedBank = true;
                    $unassignedBank['out'] += $amount;
                } else {
                    $bankTotals[$bankKey]['out'] += $amount;
                }
                $customers[$custId]['refund']['transfers'][$bankKey] =
                    ($customers[$custId]['refund']['transfers'][$bankKey] ?? 0.0) + $amount;
            }
        }

        if ($hasUnassignedBank) {
            $bankAccounts[] = [
                'key' => 'unassigned',
                'id' => null,
                'label' => 'Unassigned Bank',
            ];
            $bankTotals['unassigned'] = $unassignedBank;
            $bankKeys[] = 'unassigned';
        }

        // Ensure every customer row has all bank keys (including 'unassigned' if added)
        foreach ($customers as &$row) {
            foreach (['invoice', 'refund', 'credit_payment'] as $sec) {
                foreach ($bankKeys as $bk) {
                    $row[$sec]['transfers'][$bk] = round((float) ($row[$sec]['transfers'][$bk] ?? 0.0), 2);
                }
            }
            foreach (['invoice', 'credit_payment'] as $sec) {
                foreach ($bankKeys as $bk) {
                    $row[$sec]['pos'][$bk] = round((float) ($row[$sec]['pos'][$bk] ?? 0.0), 2);
                }
            }
        }
        unset($row);

        // Sort rows alphabetically by customer name
        uasort($customers, static fn (array $a, array $b): int => strcasecmp($a['customer_name'], $b['customer_name']));
        $rows = array_values($customers);

        // Compute Totals Row
        $totals = $this->computeTotals($rows, $bankKeys);

        // Build Account-Level Expected vs Actual Breakdown
        $savedReconciliation = $this->findSavedReconciliation($date, $department, $cashierId);
        $accounts = $this->buildAccountBreakdown(
            $cashierCash,
            $cashierPos,
            $chequeTotal,
            $bankAccounts,
            $bankTotals,
            $savedReconciliation,
        );

        return [
            'date' => $date,
            'department' => $department,
            'cashier_id' => $cashierId,
            'bank_accounts' => $bankAccounts,
            'has_unassigned_bank' => $hasUnassignedBank,
            'rows' => $rows,
            'totals' => $totals,
            'accounts' => $accounts,
            'reconciliation' => $savedReconciliation,
        ];
    }

    /**
     * Save or confirm actual amounts entered by an authorized user for the given scope.
     *
     * @param  array<string, mixed>  $actualAmountsByAccountKey
     */
    public function saveReconciliation(
        string $date,
        string $department,
        ?int $cashierId,
        array $actualAmountsByAccountKey,
        ?string $notes = null,
        ?int $reconciledByUserId = null,
    ): DailyReconciliation {
        $department = $this->normalizeDepartmentFilter($department);
        $report = $this->buildReport($date, $department, $cashierId);
        $scopeCashierKey = $cashierId ?? 0;

        return DB::transaction(function () use (
            $date,
            $department,
            $cashierId,
            $scopeCashierKey,
            $actualAmountsByAccountKey,
            $notes,
            $reconciledByUserId,
            $report,
        ): DailyReconciliation {
            $reconciliation = DailyReconciliation::updateOrCreate(
                [
                    'reconciliation_date' => $date,
                    'department' => $department,
                    'scope_cashier_key' => $scopeCashierKey,
                ],
                [
                    'cashier_id' => $cashierId,
                    'status' => 'submitted',
                    'notes' => $notes,
                    'reconciled_by' => $reconciledByUserId,
                    'reconciled_at' => now(),
                ],
            );

            $activeKeys = [];

            foreach ($report['accounts'] as $account) {
                $key = $account['account_key'];
                $activeKeys[] = $key;
                $expected = round((float) $account['expected_amount'], 2);

                $rawActual = $actualAmountsByAccountKey[$key] ?? null;
                $actual = ($rawActual !== null && $rawActual !== '' && is_numeric($rawActual))
                    ? round((float) $rawActual, 2)
                    : null;

                $difference = $actual !== null ? round($actual - $expected, 2) : null;

                DailyReconciliationItem::updateOrCreate(
                    [
                        'daily_reconciliation_id' => $reconciliation->id,
                        'account_key' => $key,
                    ],
                    [
                        'account_type' => $account['account_type'],
                        'account_label' => $account['account_label'],
                        'user_id' => $account['user_id'],
                        'pos_terminal_id' => $account['pos_terminal_id'],
                        'bank_account_id' => $account['bank_account_id'],
                        'expected_amount' => $expected,
                        'actual_amount' => $actual,
                        'difference' => $difference,
                    ],
                );
            }

            if ($activeKeys !== []) {
                DailyReconciliationItem::query()
                    ->where('daily_reconciliation_id', $reconciliation->id)
                    ->whereNotIn('account_key', $activeKeys)
                    ->delete();
            }

            return $reconciliation->fresh('items');
        });
    }

    /**
     * @return Collection<int, object>
     */
    private function queryPaymentMethodItems(string $date, string $department, ?int $cashierId): Collection
    {
        if (! Schema::hasTable('paymentmethoditems')) {
            return collect();
        }

        $query = DB::table('paymentmethoditems as pmi')
            ->leftJoin('customers as c', 'c.id', '=', 'pmi.customer_id')
            ->leftJoin('invoices as inv', function ($join): void {
                $join->on('inv.id', '=', 'pmi.invoice_id')
                    ->where('pmi.invoice_type', '=', Invoice::class);
            })
            ->leftJoin('creditpaymentlogs as cpl', function ($join): void {
                $join->on('cpl.id', '=', 'pmi.invoice_id')
                    ->where('pmi.invoice_type', '=', Creditpaymentlog::class);
            })
            ->whereDate('pmi.payment_date', $date)
            ->whereIn('pmi.invoice_type', [Invoice::class, Creditpaymentlog::class]);

        if ($cashierId !== null) {
            $query->where('pmi.user_id', $cashierId);
        }

        if ($department === self::DEPARTMENT_RETAIL) {
            // Retail never sells or collects credit; only retail invoices apply.
            $query->where('pmi.invoice_type', Invoice::class)
                ->whereRaw("LOWER(COALESCE(NULLIF(pmi.department, ''), inv.department, '')) = 'retail'");
        } elseif ($department === self::DEPARTMENT_WHOLESALE) {
            $query->where(function ($q): void {
                $q->where('pmi.invoice_type', Creditpaymentlog::class)
                    ->orWhere(function ($iq): void {
                        $iq->where('pmi.invoice_type', Invoice::class)
                            ->whereRaw("LOWER(COALESCE(NULLIF(pmi.department, ''), inv.department, '')) IN ('bulksales', 'wholesales', 'quantity', 'main store', 'bulk-sales', 'wholesale')");
                    });
            });
        }

        return $query->select([
            'pmi.id',
            'pmi.user_id',
            'pmi.customer_id',
            'pmi.paymentmethod_id',
            'pmi.invoice_type',
            'pmi.amount',
            'pmi.bank_account_id',
            'pmi.payment_info',
            'pmi.department',
            'pmi.created_at',
            DB::raw("COALESCE(inv.invoice_number, cpl.credit_number, CONCAT('#', pmi.invoice_id)) as reference_no"),
            DB::raw("COALESCE(NULLIF(pmi.department, ''), inv.department, 'wholesales') as resolved_department"),
            DB::raw("COALESCE(NULLIF(TRIM(CONCAT(COALESCE(c.firstname, ''), ' ', COALESCE(c.lastname, ''))), ''), 'Walk-in Customer') as customer_name"),
        ])->get();
    }

    /**
     * @return Collection<int, object>
     */
    private function queryCreditSales(string $date, ?int $cashierId): Collection
    {
        if (! Schema::hasTable('creditpaymentlogs')) {
            return collect();
        }

        $query = DB::table('creditpaymentlogs as cpl')
            ->leftJoin('customers as c', 'c.id', '=', 'cpl.customer_id')
            ->whereDate('cpl.payment_date', $date)
            ->where('cpl.amount', '<', 0);

        if ($cashierId !== null) {
            $query->where('cpl.user_id', $cashierId);
        }

        return $query->select([
            'cpl.id',
            'cpl.customer_id',
            'cpl.user_id',
            'cpl.amount',
            DB::raw("COALESCE(NULLIF(TRIM(CONCAT(COALESCE(c.firstname, ''), ' ', COALESCE(c.lastname, ''))), ''), 'Walk-in Customer') as customer_name"),
        ])->get();
    }

    /**
     * @return Collection<int, object>
     */
    private function queryRefunds(string $date, string $department, ?int $cashierId): Collection
    {
        if (! Schema::hasTable('invoice_returns')) {
            return collect();
        }

        $query = DB::table('invoice_returns as ir')
            ->leftJoin('customers as c', 'c.id', '=', 'ir.customer_id')
            ->leftJoin('invoices as inv', 'inv.id', '=', 'ir.invoice_id')
            ->whereDate('ir.return_date', $date)
            ->where('ir.is_customer_refunded', true)
            ->where('ir.refund_amount', '>', 0);

        if ($cashierId !== null) {
            $query->where('ir.processed_by', $cashierId);
        }

        if ($department === self::DEPARTMENT_RETAIL) {
            $query->whereRaw("LOWER(COALESCE(NULLIF(ir.department, ''), inv.department, '')) = 'retail'");
        } elseif ($department === self::DEPARTMENT_WHOLESALE) {
            $query->whereRaw("LOWER(COALESCE(NULLIF(ir.department, ''), inv.department, '')) IN ('bulksales', 'wholesales', 'quantity', 'main store', 'bulk-sales', 'wholesale')");
        }

        return $query->select([
            'ir.id',
            'ir.customer_id',
            'ir.processed_by',
            'ir.invoice_number',
            'ir.refund_amount',
            'ir.paymentmethod_id',
            'ir.refund_payment_method',
            'ir.bank_account_id',
            'ir.processed_at',
            DB::raw("COALESCE(NULLIF(ir.department, ''), inv.department, '') as resolved_department"),
            DB::raw("COALESCE(NULLIF(TRIM(CONCAT(COALESCE(c.firstname, ''), ' ', COALESCE(c.lastname, ''))), ''), 'Walk-in Customer') as customer_name"),
        ])->get();
    }

    /**
     * @return array<int, array{key: string, id: int|null, label: string}>
     */
    private function loadBankAccounts(): array
    {
        if (! Schema::hasTable('bank_accounts')) {
            return [];
        }

        return BankAccount::query()
            ->with('bank')
            ->where('status', 1)
            ->orderBy('id')
            ->get()
            ->map(function (BankAccount $account): array {
                $bankName = trim((string) ($account->bank?->name ?? ''));
                $accName = trim((string) ($account->account_name ?? ''));
                $accNo = trim((string) ($account->account_number ?? ''));

                $label = $bankName !== '' ? $bankName : ($accName !== '' ? $accName : 'Bank #' . $account->id);
                if ($accNo !== '') {
                    $label .= ' (' . $accNo . ')';
                }

                return [
                    'key' => 'bank_' . $account->id,
                    'id' => $account->id,
                    'label' => $label,
                ];
            })
            ->all();
    }

    private function resolveBankAccountId(mixed $columnBankId, mixed $paymentInfo): ?int
    {
        if ($columnBankId !== null && is_numeric($columnBankId) && (int) $columnBankId > 0) {
            return (int) $columnBankId;
        }

        if (is_string($paymentInfo) && $paymentInfo !== '') {
            $decoded = json_decode($paymentInfo, true);
            if (is_array($decoded) && ! empty($decoded['bank_account_id']) && is_numeric($decoded['bank_account_id'])) {
                return (int) $decoded['bank_account_id'];
            }
        }

        return null;
    }

    private function bankKey(?int $bankId, array $bankTotals): string
    {
        if ($bankId !== null && isset($bankTotals['bank_' . $bankId])) {
            return 'bank_' . $bankId;
        }

        return 'unassigned';
    }

    private function ensureCustomerBucket(array &$customers, int $custId, ?string $custName, array $bankKeys): void
    {
        if (isset($customers[$custId])) {
            return;
        }

        $zeroTransfers = array_fill_keys($bankKeys, 0.0);
        $showUrl = null;
        if (
            $custId > 0
            && Route::has('customer.show')
            && method_exists(\App\Http\Controllers\CustomerManager\CustomerController::class, 'show')
        ) {
            try {
                $showUrl = route('customer.show', $custId);
            } catch (\Throwable) {
                $showUrl = null;
            }
        }

        $customers[$custId] = [
            'customer_id' => $custId,
            'customer_name' => trim((string) $custName) !== '' ? trim((string) $custName) : 'Walk-in Customer',
            'customer_url' => $showUrl,
            'invoice' => [
                'cash' => 0.0,
                'pos' => $zeroTransfers,
                'cheque' => 0.0,
                'transfers' => $zeroTransfers,
            ],
            'credit' => 0.0,
            'refund' => [
                'cash' => 0.0,
                'transfers' => $zeroTransfers,
            ],
            'credit_payment' => [
                'cash' => 0.0,
                'pos' => $zeroTransfers,
                'transfers' => $zeroTransfers,
            ],
        ];
    }

    private function computeTotals(array $rows, array $bankKeys): array
    {
        $zeroTransfers = array_fill_keys($bankKeys, 0.0);
        $totals = [
            'invoice' => [
                'cash' => 0.0,
                'pos' => $zeroTransfers,
                'cheque' => 0.0,
                'transfers' => $zeroTransfers,
            ],
            'credit' => 0.0,
            'refund' => [
                'cash' => 0.0,
                'transfers' => $zeroTransfers,
            ],
            'credit_payment' => [
                'cash' => 0.0,
                'pos' => $zeroTransfers,
                'transfers' => $zeroTransfers,
            ],
        ];

        foreach ($rows as $row) {
            $totals['invoice']['cash'] += $row['invoice']['cash'];
            $totals['invoice']['cheque'] += $row['invoice']['cheque'];
            $totals['credit'] += $row['credit'];
            $totals['refund']['cash'] += $row['refund']['cash'];
            $totals['credit_payment']['cash'] += $row['credit_payment']['cash'];

            foreach ($bankKeys as $bk) {
                $totals['invoice']['pos'][$bk] += $row['invoice']['pos'][$bk] ?? 0.0;
                $totals['invoice']['transfers'][$bk] += $row['invoice']['transfers'][$bk] ?? 0.0;
                $totals['refund']['transfers'][$bk] += $row['refund']['transfers'][$bk] ?? 0.0;
                $totals['credit_payment']['pos'][$bk] += $row['credit_payment']['pos'][$bk] ?? 0.0;
                $totals['credit_payment']['transfers'][$bk] += $row['credit_payment']['transfers'][$bk] ?? 0.0;
            }
        }

        return $totals;
    }

    /**
     * Build destination account reconciliation rows (Expected, Actual, Difference).
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildAccountBreakdown(
        array $cashierCash,
        array $cashierPos,
        float $chequeTotal,
        array $bankAccounts,
        array $bankTotals,
        ?DailyReconciliation $savedReconciliation,
    ): array {
        $savedItems = $savedReconciliation
            ? $savedReconciliation->items->keyBy('account_key')
            : collect();

        $userIds = array_values(array_unique(array_filter(array_merge(
            array_keys($cashierCash),
            array_keys($cashierPos),
        ), static fn ($id): bool => (int) $id > 0)));

        $users = ($userIds !== [] && Schema::hasTable('users'))
            ? User::query()->whereIn('id', $userIds)->pluck('name', 'id')
            : collect();

        $posTerminalsByUser = ($userIds !== [] && Schema::hasTable('opay_pos_terminals'))
            ? OpayPosTerminal::query()
                ->whereIn('user_id', $userIds)
                ->orderByDesc('status')
                ->orderBy('id')
                ->get()
                ->groupBy('user_id')
            : collect();

        $accounts = [];

        // 1. Cashier Cash Drawers (In - Out)
        ksort($cashierCash);
        foreach ($cashierCash as $uid => $flow) {
            $in = round((float) ($flow['in'] ?? 0.0), 2);
            $out = round((float) ($flow['out'] ?? 0.0), 2);
            $expected = round($in - $out, 2);
            $userName = $uid > 0 ? ($users[$uid] ?? 'Cashier #' . $uid) : 'Unassigned Cashier';
            $key = 'cash:user_' . $uid;

            $accounts[] = $this->formatAccountRow(
                accountType: 'cash_drawer',
                accountKey: $key,
                accountLabel: 'Cash Drawer — ' . $userName,
                userId: $uid > 0 ? $uid : null,
                posTerminalId: null,
                bankAccountId: null,
                expected: $expected,
                savedItems: $savedItems,
                meta: "In: ₦" . number_format($in, 2) . " | Refund Out: ₦" . number_format($out, 2),
            );
        }

        // 2. Cashier Assigned POS Terminals (never combined across cashiers)
        ksort($cashierPos);
        foreach ($cashierPos as $uid => $posAmount) {
            $expected = round((float) $posAmount, 2);
            $userName = $uid > 0 ? ($users[$uid] ?? 'Cashier #' . $uid) : 'Unassigned Cashier';
            $terminal = $uid > 0 ? $posTerminalsByUser->get($uid)?->first() : null;

            $key = $terminal ? 'pos:terminal_' . $terminal->id : 'pos:user_' . $uid;
            $label = $terminal
                ? sprintf('POS Terminal: %s (%s) — %s', $terminal->name, $terminal->sn, $userName)
                : 'POS Collections — ' . $userName;

            $accounts[] = $this->formatAccountRow(
                accountType: 'pos_terminal',
                accountKey: $key,
                accountLabel: $label,
                userId: $uid > 0 ? $uid : null,
                posTerminalId: $terminal?->id,
                bankAccountId: null,
                expected: $expected,
                savedItems: $savedItems,
                meta: $terminal ? 'TN: ' . $terminal->tn : 'No OPay POS terminal assigned',
            );
        }

        // 3. Cheque Collections
        if ($chequeTotal > 0 || $savedItems->has('cheque')) {
            $accounts[] = $this->formatAccountRow(
                accountType: 'cheque',
                accountKey: 'cheque',
                accountLabel: 'Cheque Collections',
                userId: null,
                posTerminalId: null,
                bankAccountId: null,
                expected: round($chequeTotal, 2),
                savedItems: $savedItems,
                meta: 'Approved / recorded cheque payments',
            );
        }

        // 4. Configured Bank Accounts (Incoming Transfers - Outgoing Refund Transfers)
        foreach ($bankAccounts as $bank) {
            $bKey = $bank['key'];
            $in = round((float) ($bankTotals[$bKey]['in'] ?? 0.0), 2);
            $out = round((float) ($bankTotals[$bKey]['out'] ?? 0.0), 2);
            $expected = round($in - $out, 2);
            $accKey = 'bank:' . ($bank['id'] ?? 'unassigned');

            $accounts[] = $this->formatAccountRow(
                accountType: 'bank_account',
                accountKey: $accKey,
                accountLabel: 'Bank Transfer — ' . $bank['label'],
                userId: null,
                posTerminalId: null,
                bankAccountId: $bank['id'],
                expected: $expected,
                savedItems: $savedItems,
                meta: "Transfer In: ₦" . number_format($in, 2) . " | Refund Out: ₦" . number_format($out, 2),
            );
        }

        return $accounts;
    }

    private function formatAccountRow(
        string $accountType,
        string $accountKey,
        string $accountLabel,
        ?int $userId,
        ?int $posTerminalId,
        ?int $bankAccountId,
        float $expected,
        Collection $savedItems,
        string $meta,
    ): array {
        /** @var DailyReconciliationItem|null $saved */
        $saved = $savedItems->get($accountKey);
        $actual = $saved && $saved->actual_amount !== null ? round((float) $saved->actual_amount, 2) : null;
        $difference = $actual !== null ? round($actual - $expected, 2) : null;

        return [
            'account_type' => $accountType,
            'account_key' => $accountKey,
            'account_label' => $accountLabel,
            'user_id' => $userId,
            'pos_terminal_id' => $posTerminalId,
            'bank_account_id' => $bankAccountId,
            'expected_amount' => $expected,
            'actual_amount' => $actual,
            'difference' => $difference,
            'meta' => $meta,
        ];
    }

    private function findSavedReconciliation(string $date, string $department, ?int $cashierId): ?DailyReconciliation
    {
        if (! Schema::hasTable('daily_reconciliations')) {
            return null;
        }

        return DailyReconciliation::query()
            ->with('items', 'reconciledBy')
            ->whereDate('reconciliation_date', $date)
            ->where('department', $department)
            ->where('scope_cashier_key', $cashierId ?? 0)
            ->first();
    }

    public function normalizeDepartmentFilter(?string $department): string
    {
        $val = strtolower(trim((string) $department));

        return match ($val) {
            self::DEPARTMENT_WHOLESALE, 'wholesales', 'bulksales' => self::DEPARTMENT_WHOLESALE,
            self::DEPARTMENT_RETAIL => self::DEPARTMENT_RETAIL,
            default => self::DEPARTMENT_ALL,
        };
    }

    /**
     * Return line-by-line transaction analysis for a specific destination account key.
     *
     * @return array{
     *   account_key: string,
     *   in_total: float,
     *   out_total: float,
     *   net_expected: float,
     *   items: array<int, array<string, mixed>>,
     * }
     */
    public function getAccountAnalysis(
        string $date,
        string $department,
        ?int $cashierId,
        string $accountKey,
    ): array {
        $department = $this->normalizeDepartmentFilter($department);
        $bankAccounts = $this->loadBankAccounts();
        $bankTotals = array_fill_keys(array_column($bankAccounts, 'key'), true);

        $posTerminalUserId = null;
        if (str_starts_with($accountKey, 'pos:terminal_') && Schema::hasTable('opay_pos_terminals')) {
            $termId = (int) substr($accountKey, strlen('pos:terminal_'));
            $posTerminalUserId = OpayPosTerminal::query()->where('id', $termId)->value('user_id');
            $posTerminalUserId = $posTerminalUserId ? (int) $posTerminalUserId : null;
        }

        $items = [];
        $inTotal = 0.0;
        $outTotal = 0.0;

        $paymentItems = $this->queryPaymentMethodItems($date, $department, $cashierId);
        $refunds = $this->queryRefunds($date, $department, $cashierId);

        $userIds = array_values(array_unique(array_filter(array_merge(
            $paymentItems->pluck('user_id')->all(),
            $refunds->pluck('processed_by')->all(),
        ), static fn ($id): bool => is_numeric($id) && (int) $id > 0)));

        $userNames = ($userIds !== [] && Schema::hasTable('users'))
            ? User::query()->whereIn('id', $userIds)->pluck('name', 'id')
            : collect();

        foreach ($paymentItems as $item) {
            $pmId = (int) $item->paymentmethod_id;
            $amount = round((float) $item->amount, 2);
            if ($amount <= 0 || in_array($pmId, [self::PM_CREDIT, self::PM_DEPOSIT], true)) {
                continue;
            }

            $isCreditPayment = $item->invoice_type === Creditpaymentlog::class;
            $userId = $item->user_id ? (int) $item->user_id : 0;

            $itemAccountKey = null;
            $methodLabel = 'Other';
            if ($pmId === self::PM_CASH) {
                $itemAccountKey = 'cash:user_' . $userId;
                $methodLabel = 'Cash';
            } elseif (in_array($pmId, [self::PM_POS, self::PM_OPAY_POS], true)) {
                $methodLabel = $pmId === self::PM_OPAY_POS ? 'OPay POS' : 'POS';
                if (str_starts_with($accountKey, 'pos:terminal_') && $posTerminalUserId === $userId) {
                    $itemAccountKey = $accountKey;
                } else {
                    $itemAccountKey = 'pos:user_' . $userId;
                }
            } elseif ($pmId === self::PM_CHEQUE && ! $isCreditPayment) {
                $itemAccountKey = 'cheque';
                $methodLabel = 'Cheque';
            } elseif ($pmId === self::PM_TRANSFER) {
                $bankId = $this->resolveBankAccountId($item->bank_account_id, $item->payment_info);
                $bk = $this->bankKey($bankId, $bankTotals);
                $itemAccountKey = 'bank:' . ($bk === 'unassigned' ? 'unassigned' : $bankId);
                $methodLabel = 'Transfer';
            }

            if ($itemAccountKey !== $accountKey) {
                continue;
            }

            $inTotal += $amount;
            $items[] = [
                'payment_method_item_id' => (int) $item->id,
                'source' => $isCreditPayment ? 'Credit Payment' : 'Invoice Payment',
                'direction' => 'in',
                'reference' => (string) ($item->reference_no ?? ''),
                'customer_name' => (string) ($item->customer_name ?? 'Walk-in Customer'),
                'cashier_name' => $userId > 0 ? ($userNames[$userId] ?? 'User #' . $userId) : '—',
                'department' => (string) ($item->resolved_department ?? '—'),
                'method' => $methodLabel,
                'in_amount' => $amount,
                'out_amount' => 0.0,
                'time' => $item->created_at ? (string) $item->created_at : '—',
                'opay_tn' => null,
            ];
        }

        foreach ($refunds as $refund) {
            $amount = round((float) $refund->refund_amount, 2);
            if ($amount <= 0) {
                continue;
            }

            $methodUpper = strtoupper(trim((string) $refund->refund_payment_method));
            $pmId = (int) ($refund->paymentmethod_id ?? 0);
            if ($pmId === self::PM_CREDIT || in_array($methodUpper, ['CREDIT', 'CREDIT BALANCE'], true)) {
                continue;
            }

            $userId = $refund->processed_by ? (int) $refund->processed_by : 0;
            $itemAccountKey = null;
            $methodLabel = 'Refund';

            if ($pmId === self::PM_CASH || $methodUpper === InvoiceReturn::METHOD_CASH) {
                $itemAccountKey = 'cash:user_' . $userId;
                $methodLabel = 'Cash';
            } elseif ($pmId === self::PM_TRANSFER || $methodUpper === InvoiceReturn::METHOD_TRANSFER) {
                $bankId = $refund->bank_account_id ? (int) $refund->bank_account_id : null;
                $bk = $this->bankKey($bankId, $bankTotals);
                $itemAccountKey = 'bank:' . ($bk === 'unassigned' ? 'unassigned' : $bankId);
                $methodLabel = 'Transfer';
            }

            if ($itemAccountKey !== $accountKey) {
                continue;
            }

            $outTotal += $amount;
            $items[] = [
                'payment_method_item_id' => null,
                'source' => 'Refund',
                'direction' => 'out',
                'reference' => (string) ($refund->invoice_number ?? ('RET #' . $refund->id)),
                'customer_name' => (string) ($refund->customer_name ?? 'Walk-in Customer'),
                'cashier_name' => $userId > 0 ? ($userNames[$userId] ?? 'User #' . $userId) : '—',
                'department' => (string) ($refund->resolved_department ?? '—'),
                'method' => $methodLabel,
                'in_amount' => 0.0,
                'out_amount' => $amount,
                'time' => $refund->processed_at ? (string) $refund->processed_at : '—',
                'opay_tn' => null,
            ];
        }

        $pmiIds = array_values(array_filter(array_column($items, 'payment_method_item_id')));
        if ($pmiIds !== []
            && Schema::hasTable('opay_tn_transactions')
            && Schema::hasColumn('opay_tn_transactions', 'matched_payment_method_item_id')
        ) {
            $matchedTns = \App\Models\OpayTnTransaction::query()
                ->whereIn('matched_payment_method_item_id', $pmiIds)
                ->get()
                ->keyBy('matched_payment_method_item_id');

            foreach ($items as &$row) {
                $pmiId = $row['payment_method_item_id'] ?? null;
                if ($pmiId && isset($matchedTns[$pmiId])) {
                    $tn = $matchedTns[$pmiId];
                    $row['opay_tn'] = [
                        'id' => (int) $tn->id,
                        'pay_no' => $tn->pay_no,
                        'tn' => $tn->tn,
                        'sender_name' => $tn->sender_name,
                        'sender_bank' => $tn->sender_bank,
                        'amount' => (float) $tn->amount,
                        'transaction_time' => $tn->completed_time ?: $tn->transaction_time,
                        'match_confidence' => $tn->match_confidence,
                        'match_reason' => $tn->match_reason,
                    ];
                }
            }
            unset($row);
        }

        return [
            'account_key' => $accountKey,
            'in_total' => round($inTotal, 2),
            'out_total' => round($outTotal, 2),
            'net_expected' => round($inTotal - $outTotal, 2),
            'items' => $items,
        ];
    }
}
