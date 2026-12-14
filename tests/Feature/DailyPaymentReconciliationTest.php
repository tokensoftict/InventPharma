<?php

namespace Tests\Feature;

use App\Livewire\AccessControl\User\UserDatatable;
use App\Livewire\PaymentManager\AccountReconciliationComponent;
use App\Livewire\PaymentManager\AccountReconciliationReportComponent;
use App\Livewire\PaymentManager\DailyReconciliationComponent;
use App\Models\BankAccount;
use App\Models\Creditpaymentlog;
use App\Models\DailyReconciliation;
use App\Models\Invoice;
use App\Models\InvoiceReturn;
use App\Models\OpayPosTerminal;
use App\Models\Paymentmethoditem;
use App\Models\User;
use App\Services\Payment\DailyReconciliationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Junges\Kafka\Facades\Kafka;
use Livewire\Livewire;
use Tests\TestCase;

class DailyPaymentReconciliationTest extends TestCase
{
    private User $cashierJohn;
    private User $cashierMary;
    private int $gtBankId;
    private int $accessBankId;
    private int $customerAbcId;
    private int $customerXyzId;

    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';

        if (! is_writable($app->storagePath())) {
            $tmpStorage = '/tmp/psgdc-kafka-reconciliation-test-storage';
            foreach ([
                $tmpStorage,
                $tmpStorage . '/app',
                $tmpStorage . '/framework',
                $tmpStorage . '/framework/cache',
                $tmpStorage . '/framework/cache/data',
                $tmpStorage . '/framework/sessions',
                $tmpStorage . '/framework/views',
                $tmpStorage . '/logs',
            ] as $dir) {
                if (! is_dir($dir)) {
                    mkdir($dir, 0777, true);
                }
            }
            $app->useStoragePath($tmpStorage);
        }

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.sync_with_online' => 0,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        Kafka::fake();

        $this->createMinimalSchema();
        $this->seedFixtures();
    }

    public function test_routes_and_dynamic_bank_columns_work_correctly(): void
    {
        $this->assertTrue(Route::has('reports.payment.daily_reconciliation'));
        $this->assertTrue(Route::has('reports.payment.account_reconciliation_report'));
        $this->assertTrue(Route::has('payment.account_reconciliation'));

        $report = app(DailyReconciliationService::class)->buildReport('2026-12-04');

        $bankLabels = array_column($report['bank_accounts'], 'label');
        $this->assertCount(2, $bankLabels);
        $this->assertStringContainsString('GTBank', $bankLabels[0]);
        $this->assertStringContainsString('Access Bank', $bankLabels[1]);
    }

    public function test_full_reconciliation_breakdown_separates_invoice_credit_refund_and_credit_payments(): void
    {
        $date = '2026-12-04';

        // Wholesale invoice for ABC Stores handled by John: Cash 50k, OPay POS (GTBank) 20k, Cheque 10k, GTBank Transfer 30k
        $invAbcId = $this->createInvoice('INV-100', $this->customerAbcId, 'bulksales');
        $this->addPaymentItem($this->cashierJohn->id, $this->customerAbcId, 1, Invoice::class, $invAbcId, 'bulksales', $date, 50000);
        $this->addPaymentItem($this->cashierJohn->id, $this->customerAbcId, 9, Invoice::class, $invAbcId, 'bulksales', $date, 20000, $this->gtBankId);
        $this->addPaymentItem($this->cashierJohn->id, $this->customerAbcId, 8, Invoice::class, $invAbcId, 'bulksales', $date, 10000);
        // Test legacy split transfer where bank_account_id was only in payment_info JSON
        $this->addPaymentItem($this->cashierJohn->id, $this->customerAbcId, 2, Invoice::class, $invAbcId, 'bulksales', $date, 30000, null, ['bank_account_id' => $this->gtBankId]);

        // Credit sale of 100k for ABC Stores (must appear in Credit only, NOT in expected cash/bank)
        Creditpaymentlog::create([
            'credit_number' => 'CRED-001',
            'user_id' => $this->cashierJohn->id,
            'customer_id' => $this->customerAbcId,
            'invoicelog_type' => Invoice::class,
            'invoicelog_id' => $invAbcId,
            'amount' => -100000,
            'payment_date' => $date,
            'department' => 'wholesales',
        ]);

        // Cash refund of 5k for ABC Stores processed by John
        InvoiceReturn::create([
            'invoice_id' => $invAbcId,
            'invoice_number' => 'INV-100',
            'customer_id' => $this->customerAbcId,
            'department' => 'bulksales',
            'return_sequence' => 1,
            'return_reason' => InvoiceReturn::REASON_CUSTOMER_RETURNED,
            'is_customer_refunded' => true,
            'refund_status' => InvoiceReturn::REFUND_STATUS_REFUNDED,
            'refund_amount' => 5000,
            'paymentmethod_id' => 1,
            'refund_payment_method' => InvoiceReturn::METHOD_CASH,
            'processed_by' => $this->cashierJohn->id,
            'return_date' => $date,
            'processed_at' => $date . ' 12:00:00',
        ]);

        // Credit Repayment for ABC Stores received by Mary: Cash 15k + Access Bank Transfer 10k
        $credLog = Creditpaymentlog::create([
            'credit_number' => 'CRED-PAY-001',
            'user_id' => $this->cashierMary->id,
            'customer_id' => $this->customerAbcId,
            'amount' => 25000,
            'payment_date' => $date,
            'department' => 'wholesales',
        ]);
        $this->addPaymentItem($this->cashierMary->id, $this->customerAbcId, 1, Creditpaymentlog::class, $credLog->id, 'wholesales', $date, 15000);
        $this->addPaymentItem($this->cashierMary->id, $this->customerAbcId, 2, Creditpaymentlog::class, $credLog->id, 'wholesales', $date, 10000, $this->accessBankId);

        // Retail invoice for XYZ Ventures handled by Mary: POS (method 3, Access Bank) 40k + Transfer Refund of 8k from GTBank
        $invXyzId = $this->createInvoice('INV-200', $this->customerXyzId, 'retail');
        $this->addPaymentItem($this->cashierMary->id, $this->customerXyzId, 3, Invoice::class, $invXyzId, 'retail', $date, 40000, $this->accessBankId);
        InvoiceReturn::create([
            'invoice_id' => $invXyzId,
            'invoice_number' => 'INV-200',
            'customer_id' => $this->customerXyzId,
            'department' => 'retail',
            'return_sequence' => 1,
            'return_reason' => InvoiceReturn::REASON_CASHIER_MISTAKE,
            'is_customer_refunded' => true,
            'refund_status' => InvoiceReturn::REFUND_STATUS_REFUNDED,
            'refund_amount' => 8000,
            'paymentmethod_id' => 2,
            'refund_payment_method' => InvoiceReturn::METHOD_TRANSFER,
            'bank_account_id' => $this->gtBankId,
            'processed_by' => $this->cashierMary->id,
            'return_date' => $date,
            'processed_at' => $date . ' 13:00:00',
        ]);

        $service = app(DailyReconciliationService::class);
        $all = $service->buildReport($date, 'all', null);

        $this->assertCount(2, $all['rows']);
        $abc = collect($all['rows'])->firstWhere('customer_id', $this->customerAbcId);
        $xyz = collect($all['rows'])->firstWhere('customer_id', $this->customerXyzId);

        // ABC assertions
        $this->assertSame(50000.0, $abc['invoice']['cash']);
        $this->assertSame(20000.0, $abc['invoice']['pos']['bank_' . $this->gtBankId]);
        $this->assertSame(10000.0, $abc['invoice']['cheque']);
        $this->assertSame(30000.0, $abc['invoice']['transfers']['bank_' . $this->gtBankId]);
        $this->assertSame(100000.0, $abc['credit']);
        $this->assertSame(5000.0, $abc['refund']['cash']);
        $this->assertSame(15000.0, $abc['credit_payment']['cash']);
        $this->assertSame(10000.0, $abc['credit_payment']['transfers']['bank_' . $this->accessBankId]);

        // XYZ assertions
        $this->assertSame(40000.0, $xyz['invoice']['pos']['bank_' . $this->accessBankId]);
        $this->assertSame(8000.0, $xyz['refund']['transfers']['bank_' . $this->gtBankId]);

        // Account breakdown assertions:
        $accounts = collect($all['accounts'])->keyBy('account_key');

        // John's Cash Drawer: 50,000 in - 5,000 refund = 45,000
        $this->assertSame(45000.0, $accounts['cash:user_' . $this->cashierJohn->id]['expected_amount']);
        // Mary's Cash Drawer: 15,000 credit repayment in = 15,000
        $this->assertSame(15000.0, $accounts['cash:user_' . $this->cashierMary->id]['expected_amount']);

        // Separate POS terminal accounts per cashier (never combined)
        $johnPos = collect($all['accounts'])->firstWhere('user_id', $this->cashierJohn->id);
        $posAccounts = collect($all['accounts'])->where('account_type', 'pos_terminal')->keyBy('user_id');
        $this->assertSame(20000.0, $posAccounts[$this->cashierJohn->id]['expected_amount']);
        $this->assertSame(40000.0, $posAccounts[$this->cashierMary->id]['expected_amount']);
        $this->assertNotSame($posAccounts[$this->cashierJohn->id]['account_key'], $posAccounts[$this->cashierMary->id]['account_key']);

        // GTBank: 30,000 in - 8,000 refund out = 22,000
        $this->assertSame(22000.0, $accounts['bank:' . $this->gtBankId]['expected_amount']);
        // Access Bank: 10,000 credit repayment in = 10,000
        $this->assertSame(10000.0, $accounts['bank:' . $this->accessBankId]['expected_amount']);
        // Cheque: 10,000
        $this->assertSame(10000.0, $accounts['cheque']['expected_amount']);

        // Actual is null until entered
        $this->assertNull($accounts['bank:' . $this->gtBankId]['actual_amount']);
        $this->assertNull($accounts['bank:' . $this->gtBankId]['difference']);

        // Department = retail excludes wholesale & all credit sales/repayments
        $retail = $service->buildReport($date, 'retail', null);
        $this->assertCount(1, $retail['rows']);
        $this->assertSame($this->customerXyzId, $retail['rows'][0]['customer_id']);
        $this->assertSame(0.0, $retail['totals']['credit']);
        $this->assertSame(0.0, $retail['totals']['credit_payment']['cash']);

        // Combined Filter: Wholesale + Mary shows ONLY Mary's credit repayment (25k), not John's invoice or XYZ's retail
        $wholesaleMary = $service->buildReport($date, 'wholesale', $this->cashierMary->id);
        $this->assertCount(1, $wholesaleMary['rows']);
        $this->assertSame(15000.0, $wholesaleMary['totals']['credit_payment']['cash']);
        $this->assertSame(10000.0, $wholesaleMary['totals']['credit_payment']['transfers']['bank_' . $this->accessBankId]);
        $this->assertSame(0.0, $wholesaleMary['totals']['invoice']['cash']);

        // Breakdown Analysis Modal for John's Cash Drawer (50,000 In - 5,000 Refund Out = 45,000 Net Expected)
        Livewire::test(AccountReconciliationComponent::class)
            ->set('date', $date)
            ->call('viewAnalysis', 'cash:user_' . $this->cashierJohn->id, 'Cash Drawer — John Cashier')
            ->assertSet('showAnalysisModal', true)
            ->assertSet('analysisModal.in_total', 50000.0)
            ->assertSet('analysisModal.out_total', 5000.0)
            ->assertSet('analysisModal.net_expected', 45000.0)
            ->assertSee('INV-100')
            ->assertSee('ABC Stores');
    }

    public function test_historical_transfer_without_bank_account_is_handled_gracefully_and_actual_amounts_save(): void
    {
        $date = '2026-12-04';
        $invId = $this->createInvoice('INV-300', $this->customerAbcId, 'bulksales');

        // Historical transfer with null bank_account_id
        $this->addPaymentItem($this->cashierJohn->id, $this->customerAbcId, 2, Invoice::class, $invId, 'bulksales', $date, 12000, null);

        $report = app(DailyReconciliationService::class)->buildReport($date);
        $this->assertTrue($report['has_unassigned_bank']);
        $accounts = collect($report['accounts'])->keyBy('account_key');
        $this->assertSame(12000.0, $accounts['bank:unassigned']['expected_amount']);

        // AccountReconciliationComponent saveReconciliation calculates Difference = Actual - Expected
        Livewire::test(AccountReconciliationComponent::class)
            ->set('date', $date)
            ->set('actualAmounts.bank:unassigned', '11500')
            ->set('notes', '₦500 bank charge')
            ->call('saveReconciliation')
            ->assertHasNoErrors()
            ->assertSee('TOTAL')
            ->assertSee('₦12,000.00')
            ->assertSee('₦11,500.00')
            ->assertSee('-₦500.00 (Short)');

        Livewire::test(DailyReconciliationComponent::class)
            ->set('date', $date)
            ->assertHasNoErrors()
            ->assertSee('John Cashier')
            ->assertSee('Mary Cashier')
            ->assertDontSee('Non Cashier Admin');

        Livewire::test(AccountReconciliationComponent::class)
            ->set('date', $date)
            ->assertSee('John Cashier')
            ->assertDontSee('Non Cashier Admin');

        // Toggle Non Cashier Admin -> Cashier via UserDatatable
        $admin = User::where('name', 'Non Cashier Admin')->firstOrFail();
        $this->assertFalse($admin->is_cashier);
        (new UserDatatable())->toggleCashier($admin);
        $this->assertTrue($admin->fresh()->is_cashier);

        Livewire::test(DailyReconciliationComponent::class)
            ->set('date', $date)
            ->assertSee('Non Cashier Admin')
            ->assertSee('Print')
            ->assertSee('Export Excel')
            ->call('exportExcel')
            ->assertFileDownloaded('daily-payment-reconciliation-' . $date . '-all.xlsx');

        $saved = DailyReconciliation::with('items')->firstOrFail();
        $item = $saved->items->firstWhere('account_key', 'bank:unassigned');
        $this->assertSame(12000.0, $item->expected_amount);
        $this->assertSame(11500.0, $item->actual_amount);
        $this->assertSame(-500.0, $item->difference);

        // Saved Account Reconciliation Report under Payment Report shows and filters saved records
        Livewire::test(AccountReconciliationReportComponent::class)
            ->set('fromDate', $date)
            ->set('toDate', $date)
            ->set('varianceFilter', 'short')
            ->assertSee('₦12,000.00')
            ->assertSee('₦11,500.00')
            ->assertSee('-₦500.00 (Short)')
            ->call('viewDetails', $saved->id)
            ->assertSet('showDetailsModal', true)
            ->assertSet('selectedReconciliation.difference_total', -500.0)
            ->call('closeDetails')
            ->set('varianceFilter', 'over')
            ->assertDontSee('₦500 bank charge');
    }

    private function createInvoice(string $number, int $customerId, string $department): int
    {
        return DB::table('invoices')->insertGetId([
            'invoice_number' => $number,
            'customer_id' => $customerId,
            'department' => $department,
            'in_department' => $department,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function addPaymentItem(
        int $userId,
        int $customerId,
        int $pmId,
        string $invoiceType,
        int $invoiceId,
        string $department,
        string $date,
        float $amount,
        ?int $bankAccountId = null,
        ?array $paymentInfo = null,
    ): void {
        Paymentmethoditem::create([
            'user_id' => $userId,
            'customer_id' => $customerId,
            'paymentmethod_id' => $pmId,
            'invoice_type' => $invoiceType,
            'invoice_id' => $invoiceId,
            'department' => $department,
            'payment_date' => $date,
            'amount' => $amount,
            'bank_account_id' => $bankAccountId,
            'payment_info' => $paymentInfo ? json_encode($paymentInfo) : null,
        ]);
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('firstname')->nullable();
            $table->string('lastname')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('banks', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bank_id')->nullable();
            $table->string('account_number')->nullable();
            $table->string('account_name')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('department')->nullable();
            $table->string('in_department')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('invoice_type')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('invoice_number')->nullable();
            $table->date('payment_date')->nullable();
            $table->decimal('total_paid', 20, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('paymentmethods', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
        });

        Schema::create('paymentmethoditems', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('paymentmethod_id')->nullable();
            $table->string('invoice_type');
            $table->unsignedBigInteger('invoice_id');
            $table->string('department', 120)->nullable();
            $table->date('payment_date');
            $table->decimal('amount', 20, 4);
            $table->text('payment_info')->nullable();
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->decimal('amount_tendered')->nullable();
            $table->timestamps();
        });

        Schema::create('creditpaymentlogs', function (Blueprint $table) {
            $table->id();
            $table->string('credit_number')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('paymentmethod_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('paymentmethoditem_id')->nullable();
            $table->string('invoicelog_type')->nullable();
            $table->unsignedBigInteger('invoicelog_id')->nullable();
            $table->decimal('amount', 20, 5);
            $table->date('payment_date');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_25_150000_create_invoice_returns_table.php']);
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_03_180000_create_opay_pos_terminals_table.php']);
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_04_110000_add_department_to_creditpaymentlogs_table.php']);
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_04_110001_create_daily_reconciliations_tables.php']);
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_04_124000_add_is_cashier_to_users_table.php']);
    }

    private function seedFixtures(): void
    {
        $this->cashierJohn = new User();
        $this->cashierJohn->forceFill(['name' => 'John Cashier', 'department_id' => 3, 'status' => 1, 'is_cashier' => true])->save();

        $this->cashierMary = new User();
        $this->cashierMary->forceFill(['name' => 'Mary Cashier', 'department_id' => 4, 'status' => 1, 'is_cashier' => true])->save();

        $nonCashier = new User();
        $nonCashier->forceFill(['name' => 'Non Cashier Admin', 'department_id' => 5, 'status' => 1, 'is_cashier' => false])->save();

        OpayPosTerminal::create([
            'name' => 'OPay POS John',
            'merchant_id' => '256622040884148',
            'sn' => 'SN-JOHN-01',
            'tn' => '6111111111',
            'user_id' => $this->cashierJohn->id,
            'status' => true,
        ]);

        OpayPosTerminal::create([
            'name' => 'OPay POS Mary',
            'merchant_id' => '256622040884148',
            'sn' => 'SN-MARY-02',
            'tn' => '6222222222',
            'user_id' => $this->cashierMary->id,
            'status' => true,
        ]);

        $gtId = DB::table('banks')->insertGetId(['name' => 'GTBank', 'created_at' => now(), 'updated_at' => now()]);
        $accessId = DB::table('banks')->insertGetId(['name' => 'Access Bank', 'created_at' => now(), 'updated_at' => now()]);

        $this->gtBankId = BankAccount::create([
            'bank_id' => $gtId,
            'account_number' => '0123456789',
            'account_name' => 'PSGDC GTBank',
            'status' => true,
        ])->id;

        $this->accessBankId = BankAccount::create([
            'bank_id' => $accessId,
            'account_number' => '0987654321',
            'account_name' => 'PSGDC Access',
            'status' => true,
        ])->id;

        // Note: customer.user_id is intentionally different from transaction cashiers to verify we filter by transaction cashier
        $this->customerAbcId = DB::table('customers')->insertGetId([
            'firstname' => 'ABC',
            'lastname' => 'Stores',
            'user_id' => $this->cashierMary->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->customerXyzId = DB::table('customers')->insertGetId([
            'firstname' => 'XYZ',
            'lastname' => 'Ventures',
            'user_id' => $this->cashierJohn->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
