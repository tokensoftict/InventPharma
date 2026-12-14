<?php

namespace App\Livewire\PaymentManager;

use App\Models\User;
use App\Services\Payment\DailyReconciliationService;
use App\Traits\LivewireAlert;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Livewire\Component;

class AccountReconciliationComponent extends Component
{
    use LivewireAlert;

    public string $date = '';
    public string $department = DailyReconciliationService::DEPARTMENT_ALL;
    public string $cashier_id = '';

    /** @var array<string, mixed> */
    public array $actualAmounts = [];

    public string $notes = '';

    public bool $showAnalysisModal = false;
    public ?array $analysisModal = null;

    public function mount(): void
    {
        $this->date = request()->query('date', function_exists('dailyDate') ? dailyDate() : now()->format('Y-m-d'));
        $this->department = app(DailyReconciliationService::class)->normalizeDepartmentFilter(
            (string) request()->query('department', DailyReconciliationService::DEPARTMENT_ALL)
        );
        $this->cashier_id = (string) request()->query('cashier_id', '');
        $this->syncActualInputsFromReport();
    }

    public function updatedDate(): void
    {
        $this->syncActualInputsFromReport();
    }

    public function updatedDepartment(): void
    {
        $this->syncActualInputsFromReport();
    }

    public function updatedCashierId(): void
    {
        $this->syncActualInputsFromReport();
    }

    public function resetFilters(): void
    {
        $this->date = function_exists('dailyDate') ? dailyDate() : now()->format('Y-m-d');
        $this->department = DailyReconciliationService::DEPARTMENT_ALL;
        $this->cashier_id = '';
        $this->closeAnalysis();
        $this->syncActualInputsFromReport();
    }

    public function viewAnalysis(string $accountKey, string $accountLabel, DailyReconciliationService $service): void
    {
        $analysis = $service->getAccountAnalysis(
            date: $this->date ?: (function_exists('dailyDate') ? dailyDate() : now()->format('Y-m-d')),
            department: $this->department,
            cashierId: $this->resolvedCashierId(),
            accountKey: $accountKey,
        );

        $this->analysisModal = array_merge($analysis, [
            'account_label' => $accountLabel,
        ]);
        $this->showAnalysisModal = true;
    }

    public function closeAnalysis(): void
    {
        $this->showAnalysisModal = false;
        $this->analysisModal = null;
    }

    public function saveReconciliation(DailyReconciliationService $service): void
    {
        if (
            auth()->check()
            && ! userCanView('payment.account_reconciliation')
            && ! userCanView('reports.payment.daily_reconciliation.reconcile')
        ) {
            abort(403, 'You do not have permission to save reconciliation actual amounts.');
        }

        $this->validate([
            'date' => ['required', 'date'],
            'department' => ['required', Rule::in([
                DailyReconciliationService::DEPARTMENT_ALL,
                DailyReconciliationService::DEPARTMENT_WHOLESALE,
                DailyReconciliationService::DEPARTMENT_RETAIL,
            ])],
            'cashier_id' => ['nullable', 'integer'],
            'actualAmounts.*' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $service->saveReconciliation(
            date: $this->date,
            department: $this->department,
            cashierId: $this->resolvedCashierId(),
            actualAmountsByAccountKey: $this->actualAmounts,
            notes: trim($this->notes) !== '' ? trim($this->notes) : null,
            reconciledByUserId: auth()->id(),
        );

        $this->syncActualInputsFromReport();

        $this->alert('success', 'Account Reconciliation', [
            'position' => 'center',
            'timer' => 2000,
            'toast' => false,
            'text' => 'Reconciliation actual amounts saved successfully.',
        ]);
    }

    public function render(DailyReconciliationService $service)
    {
        $report = $service->buildReport(
            date: $this->date ?: (function_exists('dailyDate') ? dailyDate() : now()->format('Y-m-d')),
            department: $this->department,
            cashierId: $this->resolvedCashierId(),
        );

        $cashiers = Schema::hasTable('users')
            ? User::query()
                ->where('status', 1)
                ->when(Schema::hasColumn('users', 'is_cashier'), fn ($q) => $q->where('is_cashier', true))
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        return view('livewire.payment-manager.account-reconciliation-component', [
            'report' => $report,
            'cashiers' => $cashiers,
        ]);
    }

    private function syncActualInputsFromReport(): void
    {
        $service = app(DailyReconciliationService::class);
        $report = $service->buildReport(
            date: $this->date ?: (function_exists('dailyDate') ? dailyDate() : now()->format('Y-m-d')),
            department: $this->department,
            cashierId: $this->resolvedCashierId(),
        );

        $this->actualAmounts = [];
        foreach ($report['accounts'] as $account) {
            $this->actualAmounts[$account['account_key']] = $account['actual_amount'] !== null
                ? (string) $account['actual_amount']
                : '';
        }

        $this->notes = (string) ($report['reconciliation']?->notes ?? '');
    }

    private function resolvedCashierId(): ?int
    {
        return ($this->cashier_id !== '' && is_numeric($this->cashier_id) && (int) $this->cashier_id > 0)
            ? (int) $this->cashier_id
            : null;
    }
}
