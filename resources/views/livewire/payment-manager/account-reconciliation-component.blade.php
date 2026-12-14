<div>
    @php
        $accounts = $report['accounts'];
        $savedRec = $report['reconciliation'];
        $canReconcile = !auth()->check()
            || userCanView('payment.account_reconciliation')
            || userCanView('reports.payment.daily_reconciliation.reconcile');

        $fmtTotal = static function (float|int $amount): string {
            return '₦' . number_format(round((float) $amount, 2), 2);
        };
    @endphp

    {{-- ── Filters Card ───────────────────────────────────────────────────── --}}
    <div class="card mb-3">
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
                Loading destination account expectations...
            </div>
        </div>
    </div>

    {{-- ── Account Reconciliation: Expected vs Actual & Difference ─────────── --}}
    <div class="card">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h5 class="card-title mb-0">Account Reconciliation (Expected vs Actual) — {{ $report['date'] }}</h5>
                <small class="text-muted">
                    Enter the physical cash, POS terminal batch total, cheque total, and bank statement amounts received.
                    <strong>Difference = Actual − Expected</strong>.
                </small>
            </div>
            <div class="d-flex align-items-center gap-2">
                @if(Route::has('reports.payment.daily_reconciliation') && (!auth()->check() || userCanView('reports.payment.daily_reconciliation')))
                    <a href="{{ route('reports.payment.daily_reconciliation') }}" class="btn btn-sm btn-outline-primary">
                        <i class="bx bx-table me-1"></i>View Customer Breakdown
                    </a>
                @endif
                @if($savedRec)
                    <span class="badge bg-info">
                        Confirmed {{ $savedRec->reconciled_at?->format('Y-m-d H:i') }}
                        @if($savedRec->reconciledBy)
                            by {{ $savedRec->reconciledBy->name }}
                        @endif
                    </span>
                @else
                    <span class="badge bg-warning text-dark">Pending Confirmation</span>
                @endif
            </div>
        </div>

        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-bordered align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Destination Account</th>
                            <th>Breakdown</th>
                            <th class="text-end" style="width: 180px;">Expected Amount</th>
                            <th class="text-end" style="width: 210px;">Actual Amount (₦)</th>
                            <th class="text-end" style="width: 180px;">Difference</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $totalExpected = 0.0;
                            $totalActual = 0.0;
                            $enteredCount = 0;
                        @endphp
                        @forelse($accounts as $account)
                            @php
                                $aKey = $account['account_key'];
                                $expectedVal = round((float) $account['expected_amount'], 2);
                                $totalExpected += $expectedVal;
                                $rawInput = $actualAmounts[$aKey] ?? '';
                                $liveActual = ($rawInput !== '' && is_numeric($rawInput)) ? round((float) $rawInput, 2) : null;
                                if ($liveActual !== null) {
                                    $totalActual += $liveActual;
                                    $enteredCount++;
                                }
                                $liveDiff = $liveActual !== null ? round($liveActual - $expectedVal, 2) : null;
                            @endphp
                            <tr wire:key="acc-rec-{{ $aKey }}">
                                <td class="fw-semibold">{{ $account['account_label'] }}</td>
                                <td class="text-muted small">
                                    <div>{{ $account['meta'] }}</div>
                                    <button
                                        type="button"
                                        wire:click="viewAnalysis('{{ $aKey }}', @js($account['account_label']))"
                                        wire:loading.attr="disabled"
                                        class="btn btn-sm btn-outline-info py-0 px-2 mt-1"
                                    >
                                        <span wire:loading wire:target="viewAnalysis('{{ $aKey }}', @js($account['account_label']))" class="spinner-border spinner-border-sm me-1" role="status"></span>
                                        <i wire:loading.remove wire:target="viewAnalysis('{{ $aKey }}', @js($account['account_label']))" class="bx bx-list-ul me-1"></i>
                                        View Analysis
                                    </button>
                                </td>
                                <td class="text-end fw-semibold">{{ $fmtTotal($expectedVal) }}</td>
                                <td>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        wire:model.live.debounce.300ms="actualAmounts.{{ $aKey }}"
                                        class="form-control form-control-sm text-end"
                                        placeholder="Enter actual..."
                                        @disabled(!$canReconcile)
                                    >
                                    @error("actualAmounts.{$aKey}")
                                        <span class="text-danger small">{{ $message }}</span>
                                    @enderror
                                </td>
                                <td class="text-end fw-bold">
                                    @if($liveDiff === null)
                                        <span class="text-muted">Not Entered</span>
                                    @elseif(abs($liveDiff) < 0.005)
                                        <span class="text-success">₦0.00 (Balanced)</span>
                                    @elseif($liveDiff < 0)
                                        <span class="text-danger">-₦{{ number_format(abs($liveDiff), 2) }} (Short)</span>
                                    @else
                                        <span class="text-primary">+₦{{ number_format($liveDiff, 2) }} (Over)</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-center text-muted py-3">
                                    No destination accounts with activity or bank configurations found.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if(count($accounts) > 0)
                        @php
                            $totalDiff = $enteredCount > 0 ? round($totalActual - $totalExpected, 2) : null;
                        @endphp
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td colspan="2">TOTAL</td>
                                <td class="text-end">{{ $fmtTotal($totalExpected) }}</td>
                                <td class="text-end">
                                    @if($enteredCount > 0)
                                        {{ $fmtTotal($totalActual) }}
                                    @else
                                        <span class="text-muted fw-normal">Not Entered</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    @if($totalDiff === null)
                                        <span class="text-muted fw-normal">Not Entered</span>
                                    @elseif(abs($totalDiff) < 0.005)
                                        <span class="text-success">₦0.00 (Balanced)</span>
                                    @elseif($totalDiff < 0)
                                        <span class="text-danger">-₦{{ number_format(abs($totalDiff), 2) }} (Short)</span>
                                    @else
                                        <span class="text-primary">+₦{{ number_format($totalDiff, 2) }} (Over)</span>
                                    @endif
                                </td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>

            <div class="row g-3 mt-1 align-items-end">
                <div class="col-md-9">
                    <label class="form-label fw-semibold">Reconciliation Notes</label>
                    <textarea wire:model="notes" class="form-control" rows="2" placeholder="Optional remarks on any cash shortage, overage, or pending bank settlement..." @disabled(!$canReconcile)></textarea>
                </div>
                @if($canReconcile)
                    <div class="col-md-3 text-md-end">
                        <button type="button" wire:click="saveReconciliation" wire:loading.attr="disabled" class="btn btn-primary w-100">
                            <span wire:loading wire:target="saveReconciliation" class="spinner-border spinner-border-sm me-1" role="status"></span>
                            <i wire:loading.remove wire:target="saveReconciliation" class="bx bx-check-double me-1"></i>
                            Save &amp; Confirm Reconciliation
                        </button>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- ── Breakdown Analysis Modal ──────────────────────────────────────── --}}
    @if($showAnalysisModal && $analysisModal)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" style="background-color: rgba(0,0,0,0.5);">
            <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title mb-0">{{ $analysisModal['account_label'] }} — Breakdown Analysis</h5>
                            <small class="text-muted">
                                Date: <strong>{{ $report['date'] }}</strong>
                                | Total In: <strong class="text-success">{{ $fmtTotal($analysisModal['in_total']) }}</strong>
                                | Refund Out: <strong class="text-danger">{{ $fmtTotal($analysisModal['out_total']) }}</strong>
                                | Net Expected: <strong class="text-primary">{{ $fmtTotal($analysisModal['net_expected']) }}</strong>
                            </small>
                        </div>
                        <button type="button" class="btn-close" wire:click="closeAnalysis" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-0">
                        <div class="table-responsive">
                            <table class="table table-bordered table-sm table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>#</th>
                                        <th>Source</th>
                                        <th>Reference</th>
                                        <th>Customer</th>
                                        <th>Cashier</th>
                                        <th>Department</th>
                                        <th>Method</th>
                                        <th>OPay TN Match</th>
                                        <th class="text-end">In (+)</th>
                                        <th class="text-end">Refund Out (−)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($analysisModal['items'] as $idx => $item)
                                        <tr>
                                            <td>{{ $idx + 1 }}</td>
                                            <td>
                                                @if($item['direction'] === 'out')
                                                    <span class="badge bg-danger">{{ $item['source'] }}</span>
                                                @elseif($item['source'] === 'Credit Payment')
                                                    <span class="badge bg-success">{{ $item['source'] }}</span>
                                                @else
                                                    <span class="badge bg-primary">{{ $item['source'] }}</span>
                                                @endif
                                            </td>
                                            <td class="font-monospace">{{ $item['reference'] }}</td>
                                            <td>{{ $item['customer_name'] }}</td>
                                            <td>{{ $item['cashier_name'] }}</td>
                                            <td>{{ ucfirst($item['department']) }}</td>
                                            <td>{{ $item['method'] }}</td>
                                            <td>
                                                @if(!empty($item['opay_tn']))
                                                    <span class="badge bg-success-subtle text-success border border-success-subtle">
                                                        Matched ({{ ucfirst($item['opay_tn']['match_confidence'] ?? 'auto') }})
                                                    </span>
                                                    <div class="small font-monospace text-dark mt-1">
                                                        {{ $item['opay_tn']['pay_no'] }}
                                                    </div>
                                                    @if(!empty($item['opay_tn']['sender_name']) || !empty($item['opay_tn']['sender_bank']))
                                                        <div class="small text-muted">
                                                            {{ trim(($item['opay_tn']['sender_name'] ?? '') . (!empty($item['opay_tn']['sender_bank']) ? ' · ' . $item['opay_tn']['sender_bank'] : '')) }}
                                                        </div>
                                                    @endif
                                                    @if(!empty($item['opay_tn']['transaction_time']))
                                                        <div class="small text-muted">{{ $item['opay_tn']['transaction_time'] }}</div>
                                                    @endif
                                                @elseif($item['direction'] === 'in' && in_array($item['method'], ['Transfer', 'POS', 'OPay POS'], true))
                                                    <span class="text-muted small">Not linked</span>
                                                @else
                                                    <span class="text-muted">—</span>
                                                @endif
                                            </td>
                                            <td class="text-end text-success fw-semibold">
                                                {{ $item['in_amount'] > 0 ? $fmtTotal($item['in_amount']) : '—' }}
                                            </td>
                                            <td class="text-end text-danger fw-semibold">
                                                {{ $item['out_amount'] > 0 ? $fmtTotal($item['out_amount']) : '—' }}
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="10" class="text-center text-muted py-4">
                                                No transactions found for this account under the selected filters.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                                @if(count($analysisModal['items']) > 0)
                                    <tfoot class="table-light fw-bold">
                                        <tr>
                                            <td colspan="8">TOTAL (Net Expected: {{ $fmtTotal($analysisModal['net_expected']) }})</td>
                                            <td class="text-end text-success">{{ $fmtTotal($analysisModal['in_total']) }}</td>
                                            <td class="text-end text-danger">{{ $fmtTotal($analysisModal['out_total']) }}</td>
                                        </tr>
                                    </tfoot>
                                @endif
                            </table>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" wire:click="closeAnalysis">Close</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
