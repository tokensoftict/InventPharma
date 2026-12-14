<div>
    @php
        $fmtTotal = static function (float|int $amount): string {
            return '₦' . number_format(round((float) $amount, 2), 2);
        };
    @endphp

    {{-- ── Filters Card ───────────────────────────────────────────────────── --}}
    <div class="card mb-3">
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-md-2 col-sm-6">
                    <label class="form-label fw-semibold">From Date</label>
                    <input type="date" wire:model.live="fromDate" class="form-control">
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label fw-semibold">To Date</label>
                    <input type="date" wire:model.live="toDate" class="form-control">
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label fw-semibold">Department</label>
                    <select wire:model.live="department" class="form-select">
                        <option value="">All Scopes</option>
                        <option value="all">All Departments</option>
                        <option value="wholesale">Wholesale</option>
                        <option value="retail">Retail</option>
                    </select>
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label fw-semibold">Cashier</label>
                    <select wire:model.live="cashier_id" class="form-select">
                        <option value="">All Cashiers</option>
                        @foreach($cashiers as $cashier)
                            <option value="{{ $cashier->id }}">{{ $cashier->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label fw-semibold">Reconciled By</label>
                    <select wire:model.live="reconciled_by" class="form-select">
                        <option value="">Anyone</option>
                        @foreach($allUsers as $u)
                            <option value="{{ $u->id }}">{{ $u->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label fw-semibold">Variance Status</label>
                    <select wire:model.live="varianceFilter" class="form-select">
                        <option value="all">All</option>
                        <option value="balanced">Balanced</option>
                        <option value="short">Short</option>
                        <option value="over">Over</option>
                        <option value="discrepancy">Any Discrepancy</option>
                        <option value="pending">Pending Actuals</option>
                    </select>
                </div>
            </div>

            <div class="row g-3 mt-1 align-items-end">
                <div class="col-md-8">
                    <div class="input-group">
                        <span class="input-group-text"><i class="bx bx-search"></i></span>
                        <input type="text" wire:model.live.debounce.300ms="search" class="form-control" placeholder="Search by notes, account label, cashier, or user...">
                    </div>
                </div>
                <div class="col-md-2">
                    <button type="button" wire:click="resetFilters" class="btn btn-outline-secondary w-100">
                        <i class="bx bx-reset me-1"></i>Reset Filters
                    </button>
                </div>
                <div class="col-md-2">
                    @if(Route::has('payment.account_reconciliation') && (!auth()->check() || userCanView('payment.account_reconciliation')))
                        <a href="{{ route('payment.account_reconciliation') }}" class="btn btn-primary w-100">
                            <i class="bx bx-plus me-1"></i>New / Edit
                        </a>
                    @endif
                </div>
            </div>

            <div wire:loading class="mt-2 text-primary small">
                <span class="spinner-border spinner-border-sm me-1" role="status"></span>
                Querying saved reconciliations...
            </div>
        </div>
    </div>

    {{-- ── Saved Reconciliations Table ────────────────────────────────────── --}}
    <div class="card">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h5 class="card-title mb-0">Saved Account Reconciliations ({{ $summary['count'] }})</h5>
                <small class="text-muted">
                    Expected Total: <strong>{{ $fmtTotal($summary['expected']) }}</strong>
                    | Actual Total: <strong>{{ $summary['actual'] !== null ? $fmtTotal($summary['actual']) : 'Not Entered' }}</strong>
                    @if($summary['difference'] !== null)
                        | Net Difference:
                        <strong class="{{ abs($summary['difference']) < 0.005 ? 'text-success' : ($summary['difference'] < 0 ? 'text-danger' : 'text-primary') }}">
                            {{ $summary['difference'] < 0 ? '-' : ($summary['difference'] > 0 ? '+' : '') }}{{ $fmtTotal(abs($summary['difference'])) }}
                        </strong>
                    @endif
                </small>
            </div>
        </div>

        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            <th>Department</th>
                            <th>Cashier Scope</th>
                            <th class="text-end">Expected Total</th>
                            <th class="text-end">Actual Total</th>
                            <th class="text-end">Difference</th>
                            <th>Reconciled By</th>
                            <th>Notes</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($records as $rec)
                            @php
                                $exp = round((float) $rec->items->sum('expected_amount'), 2);
                                $entered = $rec->items->filter(fn ($i) => $i->actual_amount !== null);
                                $act = $entered->isNotEmpty() ? round((float) $entered->sum('actual_amount'), 2) : null;
                                $diff = $act !== null ? round($act - $exp, 2) : null;
                            @endphp
                            <tr wire:key="saved-rec-{{ $rec->id }}">
                                <td class="fw-semibold text-nowrap">{{ $rec->reconciliation_date?->format('Y-m-d') }}</td>
                                <td>{{ ucfirst((string) $rec->department) }}</td>
                                <td>{{ $rec->cashier?->name ?? 'All Cashiers' }}</td>
                                <td class="text-end fw-semibold">{{ $fmtTotal($exp) }}</td>
                                <td class="text-end fw-semibold">
                                    {{ $act !== null ? $fmtTotal($act) : 'Not Entered' }}
                                </td>
                                <td class="text-end fw-bold">
                                    @if($diff === null)
                                        <span class="badge bg-warning text-dark">Pending</span>
                                    @elseif(abs($diff) < 0.005)
                                        <span class="text-success">₦0.00 (Balanced)</span>
                                    @elseif($diff < 0)
                                        <span class="text-danger">-₦{{ number_format(abs($diff), 2) }} (Short)</span>
                                    @else
                                        <span class="text-primary">+₦{{ number_format($diff, 2) }} (Over)</span>
                                    @endif
                                </td>
                                <td class="small">
                                    <div>{{ $rec->reconciledBy?->name ?? '—' }}</div>
                                    <div class="text-muted">{{ $rec->reconciled_at?->format('Y-m-d H:i') }}</div>
                                </td>
                                <td class="small text-muted">{{ \Illuminate\Support\Str::limit($rec->notes, 60) ?: '—' }}</td>
                                <td class="text-end text-nowrap">
                                    <button type="button" wire:click="viewDetails({{ $rec->id }})" class="btn btn-sm btn-outline-info">
                                        <i class="bx bx-show me-1"></i>Details
                                    </button>
                                    @if(Route::has('payment.account_reconciliation') && (!auth()->check() || userCanView('payment.account_reconciliation')))
                                        <a href="{{ route('payment.account_reconciliation', ['date' => $rec->reconciliation_date?->format('Y-m-d'), 'department' => $rec->department, 'cashier_id' => $rec->cashier_id]) }}" class="btn btn-sm btn-outline-primary">
                                            Edit
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center text-muted py-4">
                                    No saved account reconciliations found for the selected filters.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="p-3">
                {{ $records->links() }}
            </div>
        </div>
    </div>

    {{-- ── Details Modal ──────────────────────────────────────────────────── --}}
    @if($showDetailsModal && $selectedReconciliation)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" style="background-color: rgba(0,0,0,0.5);">
            <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title mb-0">
                                Reconciliation Details — {{ $selectedReconciliation['date'] }}
                            </h5>
                            <small class="text-muted">
                                Department: <strong>{{ $selectedReconciliation['department'] }}</strong>
                                | Cashier: <strong>{{ $selectedReconciliation['cashier_name'] }}</strong>
                                | Reconciled By: <strong>{{ $selectedReconciliation['reconciled_by_name'] }}</strong>
                                ({{ $selectedReconciliation['reconciled_at'] }})
                            </small>
                        </div>
                        <button type="button" class="btn-close" wire:click="closeDetails" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-0">
                        <div class="table-responsive">
                            <table class="table table-bordered table-sm align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>Destination Account</th>
                                        <th class="text-end">Expected</th>
                                        <th class="text-end">Actual</th>
                                        <th class="text-end">Difference</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($selectedReconciliation['items'] as $item)
                                        @php $d = $item['difference']; @endphp
                                        <tr>
                                            <td class="fw-semibold">{{ $item['account_label'] }}</td>
                                            <td class="text-end">{{ $fmtTotal($item['expected_amount']) }}</td>
                                            <td class="text-end">{{ $item['actual_amount'] !== null ? $fmtTotal($item['actual_amount']) : 'Not Entered' }}</td>
                                            <td class="text-end fw-bold">
                                                @if($d === null)
                                                    <span class="text-muted">Not Entered</span>
                                                @elseif(abs($d) < 0.005)
                                                    <span class="text-success">₦0.00 (Balanced)</span>
                                                @elseif($d < 0)
                                                    <span class="text-danger">-₦{{ number_format(abs($d), 2) }} (Short)</span>
                                                @else
                                                    <span class="text-primary">+₦{{ number_format($d, 2) }} (Over)</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot class="table-light fw-bold">
                                    @php $td = $selectedReconciliation['difference_total']; @endphp
                                    <tr>
                                        <td>TOTAL</td>
                                        <td class="text-end">{{ $fmtTotal($selectedReconciliation['expected_total']) }}</td>
                                        <td class="text-end">{{ $selectedReconciliation['actual_total'] !== null ? $fmtTotal($selectedReconciliation['actual_total']) : 'Not Entered' }}</td>
                                        <td class="text-end">
                                            @if($td === null)
                                                <span class="text-muted fw-normal">Not Entered</span>
                                            @elseif(abs($td) < 0.005)
                                                <span class="text-success">₦0.00 (Balanced)</span>
                                            @elseif($td < 0)
                                                <span class="text-danger">-₦{{ number_format(abs($td), 2) }} (Short)</span>
                                            @else
                                                <span class="text-primary">+₦{{ number_format($td, 2) }} (Over)</span>
                                            @endif
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        @if(!empty($selectedReconciliation['notes']))
                            <div class="p-3 bg-light border-top small">
                                <strong>Notes:</strong> {{ $selectedReconciliation['notes'] }}
                            </div>
                        @endif
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" wire:click="closeDetails">Close</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
