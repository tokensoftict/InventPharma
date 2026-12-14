<div>
    @php
        $banks = $report['bank_accounts'];
        $bankCount = max(1, count($banks));
        $rows = $report['rows'];
        $totals = $report['totals'];
        $accounts = $report['accounts'];
        $savedRec = $report['reconciliation'];
        $canReconcile = !auth()->check() || userCanView('reports.payment.daily_reconciliation.reconcile');

        $fmt = static function (float|int $amount): string {
            $val = round((float) $amount, 2);
            return abs($val) < 0.005 ? '—' : '₦' . number_format($val, 2);
        };
        $fmtTotal = static function (float|int $amount): string {
            return '₦' . number_format(round((float) $amount, 2), 2);
        };
    @endphp

    {{-- ── Filters Card ───────────────────────────────────────────────────── --}}
    <div class="card mb-3 d-print-none">
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-md-3 col-sm-6">
                    <label class="form-label fw-semibold">Business Date</label>
                    <input type="date" wire:model.live="date" class="form-control">
                </div>
                <div class="col-md-3 col-sm-6">
                    <label class="form-label fw-semibold">Department</label>
                    <select wire:model.live="department" class="form-select">
                        <option value="all">All Departments</option>
                        <option value="wholesale">Wholesale</option>
                        <option value="retail">Retail</option>
                    </select>
                </div>
                <div class="col-md-4 col-sm-8">
                    <label class="form-label fw-semibold">Cashier</label>
                    <select wire:model.live="cashier_id" class="form-select">
                        <option value="">All Cashiers</option>
                        @foreach($cashiers as $cashier)
                            <option value="{{ $cashier->id }}">{{ $cashier->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 col-sm-4 d-flex gap-2">
                    <button type="button" wire:click="resetFilters" class="btn btn-outline-secondary w-100">
                        <i class="bx bx-reset me-1"></i>Reset
                    </button>
                </div>
            </div>

            <div wire:loading class="mt-2 text-primary small">
                <span class="spinner-border spinner-border-sm me-1" role="status"></span>
                Loading reconciliation records...
            </div>
        </div>
    </div>

    {{-- ── Main Grouped Reconciliation Table ──────────────────────────────── --}}
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h5 class="card-title mb-0">Daily Payment Breakdown — {{ $report['date'] }}</h5>
                <small class="text-muted">
                    Department: <strong>{{ ucfirst($report['department']) }}</strong>
                    @if($report['cashier_id'])
                        | Cashier: <strong>{{ $cashiers->firstWhere('id', $report['cashier_id'])?->name ?? 'User #' . $report['cashier_id'] }}</strong>
                    @else
                        | Cashier: <strong>All Cashiers</strong>
                    @endif
                </small>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="text-muted small me-1">{{ count($rows) }} customer(s)</span>
                <button type="button" onclick="window.print()" class="btn btn-sm btn-outline-secondary d-print-none">
                    <i class="bx bx-printer me-1"></i>Print
                </button>
                <button type="button" wire:click="exportExcel" wire:loading.attr="disabled" class="btn btn-sm btn-outline-success d-print-none">
                    <span wire:loading wire:target="exportExcel" class="spinner-border spinner-border-sm me-1" role="status"></span>
                    <i wire:loading.remove wire:target="exportExcel" class="bx bx-spreadsheet me-1"></i>
                    Export Excel
                </button>
                @if(Route::has('payment.account_reconciliation') && (!auth()->check() || userCanView('payment.account_reconciliation')))
                    <a href="{{ route('payment.account_reconciliation', ['date' => $report['date'], 'department' => $report['department'], 'cashier_id' => $report['cashier_id']]) }}" class="btn btn-sm btn-outline-primary d-print-none">
                        <i class="bx bx-check-double me-1"></i>Account Reconciliation (Expected vs Actual)
                    </a>
                @endif
            </div>
        </div>

        <div class="card-body p-0">
            <div class="table-responsive daily-rec-table-wrap" style="overflow: auto; max-height: 72vh;">
                <table class="table table-bordered table-hover align-middle mb-0 text-nowrap" style="font-size: 0.85rem; border-collapse: separate; border-spacing: 0;">
                    <thead class="table-light text-center align-middle" style="position: sticky; top: 0; z-index: 4; background-color: #f8f9fa;">
                        {{-- Row 1: Main Headings --}}
                        <tr>
                            <th rowspan="3" class="text-start" style="position: sticky; left: 0; top: 0; z-index: 5; background-color: #f8f9fa; min-width: 200px;">
                                Customer Name
                            </th>
                            <th colspan="{{ 2 + (2 * $bankCount) }}" class="bg-primary bg-opacity-10">Invoice Payments</th>
                            <th rowspan="3" class="bg-warning bg-opacity-10" style="min-width: 120px;">Credit<br><small class="fw-normal text-muted">(Credit Sales)</small></th>
                            <th colspan="{{ 1 + $bankCount }}" class="bg-danger bg-opacity-10">Refund</th>
                            <th colspan="{{ 1 + (2 * $bankCount) }}" class="bg-success bg-opacity-10">Credit Payment</th>
                        </tr>
                        {{-- Row 2: Payment Method Subheadings --}}
                        <tr>
                            {{-- Invoice Payments --}}
                            <th rowspan="2">Cash</th>
                            <th colspan="{{ $bankCount }}">POS</th>
                            <th rowspan="2">Cheque</th>
                            <th colspan="{{ $bankCount }}">Transfer</th>
                            {{-- Refund --}}
                            <th rowspan="2">Cash</th>
                            <th colspan="{{ $bankCount }}">Transfer</th>
                            {{-- Credit Payment --}}
                            <th rowspan="2">Cash</th>
                            <th colspan="{{ $bankCount }}">POS</th>
                            <th colspan="{{ $bankCount }}">Transfer</th>
                        </tr>
                        {{-- Row 3: Dynamic Bank Account Subcolumns --}}
                        <tr>
                            {{-- Invoice POS Banks --}}
                            @forelse($banks as $bank)
                                <th class="small">{{ $bank['label'] }}</th>
                            @empty
                                <th class="small text-muted">No Bank Configured</th>
                            @endforelse

                            {{-- Invoice Transfer Banks --}}
                            @forelse($banks as $bank)
                                <th class="small">{{ $bank['label'] }}</th>
                            @empty
                                <th class="small text-muted">No Bank Configured</th>
                            @endforelse

                            {{-- Refund Transfer Banks --}}
                            @forelse($banks as $bank)
                                <th class="small">{{ $bank['label'] }}</th>
                            @empty
                                <th class="small text-muted">No Bank Configured</th>
                            @endforelse

                            {{-- Credit Payment POS Banks --}}
                            @forelse($banks as $bank)
                                <th class="small">{{ $bank['label'] }}</th>
                            @empty
                                <th class="small text-muted">No Bank Configured</th>
                            @endforelse

                            {{-- Credit Payment Transfer Banks --}}
                            @forelse($banks as $bank)
                                <th class="small">{{ $bank['label'] }}</th>
                            @empty
                                <th class="small text-muted">No Bank Configured</th>
                            @endforelse
                        </tr>
                    </thead>

                    <tbody>
                        @forelse($rows as $row)
                            <tr wire:key="rec-cust-{{ $row['customer_id'] }}">
                                <td class="fw-semibold" style="position: sticky; left: 0; z-index: 2; background-color: #ffffff;">
                                    @if(!empty($row['customer_url']))
                                        <a href="{{ $row['customer_url'] }}" class="text-decoration-none">
                                            {{ $row['customer_name'] }}
                                        </a>
                                    @else
                                        {{ $row['customer_name'] }}
                                    @endif
                                </td>

                                {{-- Invoice Payments --}}
                                <td class="text-end">{{ $fmt($row['invoice']['cash']) }}</td>
                                @forelse($banks as $bank)
                                    <td class="text-end">{{ $fmt($row['invoice']['pos'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">—</td>
                                @endforelse
                                <td class="text-end">{{ $fmt($row['invoice']['cheque']) }}</td>
                                @forelse($banks as $bank)
                                    <td class="text-end">{{ $fmt($row['invoice']['transfers'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">—</td>
                                @endforelse

                                {{-- Credit (New Credit Sales) --}}
                                <td class="text-end fw-semibold text-warning-emphasis">{{ $fmt($row['credit']) }}</td>

                                {{-- Refund --}}
                                <td class="text-end text-danger">{{ $fmt($row['refund']['cash']) }}</td>
                                @forelse($banks as $bank)
                                    <td class="text-end text-danger">{{ $fmt($row['refund']['transfers'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">—</td>
                                @endforelse

                                {{-- Credit Payment --}}
                                <td class="text-end text-success">{{ $fmt($row['credit_payment']['cash']) }}</td>
                                @forelse($banks as $bank)
                                    <td class="text-end text-success">{{ $fmt($row['credit_payment']['pos'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">—</td>
                                @endforelse
                                @forelse($banks as $bank)
                                    <td class="text-end text-success">{{ $fmt($row['credit_payment']['transfers'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">—</td>
                                @endforelse
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ 1 + (2 + (2 * $bankCount)) + 1 + (1 + $bankCount) + (1 + (2 * $bankCount)) }}" class="text-center text-muted py-4">
                                    No transactions recorded for {{ $report['date'] }} matching the selected filters.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>

                    @if(count($rows) > 0)
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td style="position: sticky; left: 0; z-index: 2; background-color: #f8f9fa;">TOTALS</td>

                                {{-- Invoice Totals --}}
                                <td class="text-end">{{ $fmtTotal($totals['invoice']['cash']) }}</td>
                                @forelse($banks as $bank)
                                    <td class="text-end">{{ $fmtTotal($totals['invoice']['pos'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">₦0.00</td>
                                @endforelse
                                <td class="text-end">{{ $fmtTotal($totals['invoice']['cheque']) }}</td>
                                @forelse($banks as $bank)
                                    <td class="text-end">{{ $fmtTotal($totals['invoice']['transfers'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">₦0.00</td>
                                @endforelse

                                {{-- Credit Total --}}
                                <td class="text-end text-warning-emphasis">{{ $fmtTotal($totals['credit']) }}</td>

                                {{-- Refund Totals --}}
                                <td class="text-end text-danger">{{ $fmtTotal($totals['refund']['cash']) }}</td>
                                @forelse($banks as $bank)
                                    <td class="text-end text-danger">{{ $fmtTotal($totals['refund']['transfers'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">₦0.00</td>
                                @endforelse

                                {{-- Credit Payment Totals --}}
                                <td class="text-end text-success">{{ $fmtTotal($totals['credit_payment']['cash']) }}</td>
                                @forelse($banks as $bank)
                                    <td class="text-end text-success">{{ $fmtTotal($totals['credit_payment']['pos'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">₦0.00</td>
                                @endforelse
                                @forelse($banks as $bank)
                                    <td class="text-end text-success">{{ $fmtTotal($totals['credit_payment']['transfers'][$bank['key']] ?? 0) }}</td>
                                @empty
                                    <td class="text-end">₦0.00</td>
                                @endforelse
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    </div>

    <style>
        @media print {
            @page {
                size: landscape;
                margin: 8mm;
            }
            .vertical-menu,
            #page-topbar,
            .footer,
            .page-title-box,
            .d-print-none {
                display: none !important;
            }
            .main-content,
            .page-content,
            .container-fluid {
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
                max-width: 100% !important;
            }
            .daily-rec-table-wrap {
                max-height: none !important;
                overflow: visible !important;
            }
            .daily-rec-table-wrap th,
            .daily-rec-table-wrap td,
            .daily-rec-table-wrap thead {
                position: static !important;
                font-size: 9px !important;
                padding: 3px 4px !important;
            }
        }
    </style>
</div>
