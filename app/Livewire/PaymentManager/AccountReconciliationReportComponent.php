<?php

namespace App\Livewire\PaymentManager;

use App\Models\DailyReconciliation;
use App\Models\User;
use App\Services\Payment\DailyReconciliationService;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Livewire\WithPagination;

class AccountReconciliationReportComponent extends Component
{
    use WithPagination;

    protected $paginationTheme = 'bootstrap';

    public string $fromDate = '';
    public string $toDate = '';
    public string $department = '';
    public string $cashier_id = '';
    public string $reconciled_by = '';
    public string $varianceFilter = 'all';
    public string $search = '';

    public bool $showDetailsModal = false;
    public ?array $selectedReconciliation = null;

    public function mount(): void
    {
        $today = function_exists('dailyDate') ? dailyDate() : now()->format('Y-m-d');
        $this->fromDate = function_exists('monthlyDateRange') ? monthlyDateRange()[0] : now()->startOfMonth()->format('Y-m-d');
        $this->toDate = $today;
    }

    public function updating($property): void
    {
        if (in_array($property, ['fromDate', 'toDate', 'department', 'cashier_id', 'reconciled_by', 'varianceFilter', 'search'], true)) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        $today = function_exists('dailyDate') ? dailyDate() : now()->format('Y-m-d');
        $this->fromDate = function_exists('monthlyDateRange') ? monthlyDateRange()[0] : now()->startOfMonth()->format('Y-m-d');
        $this->toDate = $today;
        $this->department = '';
        $this->cashier_id = '';
        $this->reconciled_by = '';
        $this->varianceFilter = 'all';
        $this->search = '';
        $this->closeDetails();
        $this->resetPage();
    }

    public function viewDetails(int $reconciliationId): void
    {
        $rec = DailyReconciliation::query()
            ->with(['items', 'cashier', 'reconciledBy'])
            ->findOrFail($reconciliationId);

        $expectedTotal = round((float) $rec->items->sum('expected_amount'), 2);
        $enteredItems = $rec->items->filter(fn ($i) => $i->actual_amount !== null);
        $actualTotal = $enteredItems->isNotEmpty() ? round((float) $enteredItems->sum('actual_amount'), 2) : null;
        $diffTotal = $actualTotal !== null ? round($actualTotal - $expectedTotal, 2) : null;

        $this->selectedReconciliation = [
            'id' => $rec->id,
            'date' => $rec->reconciliation_date?->format('Y-m-d') ?? '',
            'department' => ucfirst((string) $rec->department),
            'cashier_name' => $rec->cashier?->name ?? 'All Cashiers',
            'reconciled_by_name' => $rec->reconciledBy?->name ?? '—',
            'reconciled_at' => $rec->reconciled_at?->format('Y-m-d H:i') ?? '—',
            'notes' => $rec->notes,
            'expected_total' => $expectedTotal,
            'actual_total' => $actualTotal,
            'difference_total' => $diffTotal,
            'items' => $rec->items->map(fn ($item): array => [
                'account_label' => $item->account_label,
                'account_type' => $item->account_type,
                'expected_amount' => round((float) $item->expected_amount, 2),
                'actual_amount' => $item->actual_amount !== null ? round((float) $item->actual_amount, 2) : null,
                'difference' => $item->difference !== null ? round((float) $item->difference, 2) : null,
            ])->all(),
        ];

        $this->showDetailsModal = true;
    }

    public function closeDetails(): void
    {
        $this->showDetailsModal = false;
        $this->selectedReconciliation = null;
    }

    public function render()
    {
        $query = $this->baseFilteredQuery();

        // Compute aggregate totals across all matching records
        $allMatching = (clone $query)->with('items')->get();
        $filteredIds = $allMatching
            ->filter(fn (DailyReconciliation $rec): bool => $this->matchesVarianceFilter($rec))
            ->pluck('id')
            ->all();

        $records = DailyReconciliation::query()
            ->with(['items', 'cashier', 'reconciledBy'])
            ->whereIn('id', $filteredIds !== [] ? $filteredIds : [-1])
            ->orderByDesc('reconciliation_date')
            ->orderByDesc('reconciled_at')
            ->paginate(20);

        $grandExpected = 0.0;
        $grandActual = 0.0;
        $hasAnyActual = false;

        foreach ($allMatching as $rec) {
            if (! in_array($rec->id, $filteredIds, true)) {
                continue;
            }
            $grandExpected += (float) $rec->items->sum('expected_amount');
            $entered = $rec->items->filter(fn ($i) => $i->actual_amount !== null);
            if ($entered->isNotEmpty()) {
                $hasAnyActual = true;
                $grandActual += (float) $entered->sum('actual_amount');
            }
        }

        $grandExpected = round($grandExpected, 2);
        $grandActual = $hasAnyActual ? round($grandActual, 2) : null;
        $grandDiff = $grandActual !== null ? round($grandActual - $grandExpected, 2) : null;

        $cashiers = Schema::hasTable('users')
            ? User::query()
                ->where('status', 1)
                ->when(Schema::hasColumn('users', 'is_cashier'), fn ($q) => $q->where('is_cashier', true))
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        $allUsers = Schema::hasTable('users')
            ? User::query()->where('status', 1)->orderBy('name')->get(['id', 'name'])
            : collect();

        return view('livewire.payment-manager.account-reconciliation-report-component', [
            'records' => $records,
            'cashiers' => $cashiers,
            'allUsers' => $allUsers,
            'summary' => [
                'count' => count($filteredIds),
                'expected' => $grandExpected,
                'actual' => $grandActual,
                'difference' => $grandDiff,
            ],
        ]);
    }

    private function baseFilteredQuery()
    {
        if (! Schema::hasTable('daily_reconciliations')) {
            return DailyReconciliation::query()->whereRaw('1 = 0');
        }

        $query = DailyReconciliation::query();

        if ($this->fromDate !== '') {
            $query->whereDate('reconciliation_date', '>=', $this->fromDate);
        }
        if ($this->toDate !== '') {
            $query->whereDate('reconciliation_date', '<=', $this->toDate);
        }
        if ($this->department !== '') {
            $query->where('department', $this->department);
        }
        if ($this->cashier_id !== '' && is_numeric($this->cashier_id)) {
            $query->where('cashier_id', (int) $this->cashier_id);
        }
        if ($this->reconciled_by !== '' && is_numeric($this->reconciled_by)) {
            $query->where('reconciled_by', (int) $this->reconciled_by);
        }

        $search = trim($this->search);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like): void {
                $q->where('notes', 'like', $like)
                    ->orWhereHas('items', fn ($iq) => $iq->where('account_label', 'like', $like))
                    ->orWhereHas('cashier', fn ($uq) => $uq->where('name', 'like', $like))
                    ->orWhereHas('reconciledBy', fn ($uq) => $uq->where('name', 'like', $like));
            });
        }

        return $query;
    }

    private function matchesVarianceFilter(DailyReconciliation $rec): bool
    {
        if ($this->varianceFilter === 'all') {
            return true;
        }

        $expected = round((float) $rec->items->sum('expected_amount'), 2);
        $entered = $rec->items->filter(fn ($i) => $i->actual_amount !== null);

        if ($this->varianceFilter === 'pending') {
            return $entered->isEmpty();
        }

        if ($entered->isEmpty()) {
            return false;
        }

        $actual = round((float) $entered->sum('actual_amount'), 2);
        $diff = round($actual - $expected, 2);

        return match ($this->varianceFilter) {
            'balanced' => abs($diff) < 0.005,
            'short' => $diff <= -0.005,
            'over' => $diff >= 0.005,
            'discrepancy' => abs($diff) >= 0.005,
            default => true,
        };
    }
}
