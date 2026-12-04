<?php

namespace Tests\Feature;

use App\Enums\KafkaAction;
use App\Jobs\MatchOpayTnTransactionJob;
use App\Models\BankAccount;
use App\Models\Creditpaymentlog;
use App\Models\Invoice;
use App\Models\OpayPosTerminal;
use App\Models\OpayTnTransaction;
use App\Models\Payment;
use App\Models\Paymentmethoditem;
use App\Models\User;
use App\Services\Online\ProcessOpayTnTransactionService;
use App\Services\Payment\DailyReconciliationService;
use App\Services\Payment\OpayTnPredictionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OpayTnPredictionTest extends TestCase
{
    protected User $cashierWithPos;
    protected User $cashierWithoutPos;
    protected OpayPosTerminal $pos;

    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';

        if (! is_writable($app->storagePath())) {
            $tmpStorage = '/tmp/psgdc-kafka-opay-prediction-test-storage';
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

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('status')->default(true);
            $table->boolean('is_cashier')->default(true);
            $table->unsignedBigInteger('department_id')->default(1);
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('firstname')->nullable();
            $table->string('lastname')->nullable();
            $table->timestamps();
        });

        Schema::create('banks', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->boolean('status')->default(true);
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
            $table->string('department')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->boolean('is_stock_exchange')->default(false);
            $table->string('invoice_type')->nullable();
            $table->timestamps();
        });

        Schema::create('creditpaymentlogs', function (Blueprint $table) {
            $table->id();
            $table->string('credit_number')->nullable();
            $table->string('department')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('invoice_number')->nullable();
            $table->string('invoice_type')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->decimal('subtotal', 20, 2)->default(0);
            $table->decimal('total_paid', 20, 2)->default(0);
            $table->date('payment_date')->nullable();
            $table->string('payment_time')->nullable();
            $table->string('department')->nullable();
            $table->timestamps();
        });

        Schema::create('paymentmethoditems', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('paymentmethod_id')->nullable();
            $table->string('invoice_type')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->decimal('amount', 20, 2)->default(0);
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->text('payment_info')->nullable();
            $table->date('payment_date')->nullable();
            $table->string('department')->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('invoice_number')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('processed_by')->nullable();
            $table->unsignedBigInteger('paymentmethod_id')->nullable();
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->string('refund_payment_method')->nullable();
            $table->decimal('refund_amount', 20, 2)->default(0);
            $table->boolean('is_customer_refunded')->default(false);
            $table->date('return_date')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->string('department')->nullable();
            $table->timestamps();
        });

        (require __DIR__ . '/../../database/migrations/2026_12_03_180000_create_opay_pos_terminals_table.php')->up();
        (require __DIR__ . '/../../database/migrations/2026_12_03_180001_create_opay_tn_transactions_table.php')->up();
        (require __DIR__ . '/../../database/migrations/2026_12_04_141500_add_predictive_match_columns_to_opay_tn_transactions_table.php')->up();

        $this->cashierWithPos = User::create([
            'name' => 'Cashier With POS',
            'email' => 'withpos@example.com',
            'password' => bcrypt('secret'),
            'is_cashier' => true,
        ]);

        $this->cashierWithoutPos = User::create([
            'name' => 'Cashier No POS',
            'email' => 'nopos@example.com',
            'password' => bcrypt('secret'),
            'is_cashier' => true,
        ]);

        $this->pos = OpayPosTerminal::create([
            'user_id' => $this->cashierWithPos->id,
            'name' => 'Counter 1 OPay',
            'merchant_id' => 'MERCHANT-001',
            'sn' => 'SN-POS-001',
            'tn' => '6152950011',
            'status' => true,
        ]);
    }

    public function test_skips_matching_when_cashier_has_no_pos_or_uses_cash_only(): void
    {
        $service = app(OpayTnPredictionService::class);

        $inv = Invoice::create([
            'invoice_number' => 'INV-1001',
            'department' => 'retail',
            'customer_id' => 1,
        ]);

        // Cashier without POS paying by Transfer
        $p1 = Payment::create([
            'user_id' => $this->cashierWithoutPos->id,
            'customer_id' => 1,
            'invoice_number' => 'INV-1001',
            'invoice_type' => Invoice::class,
            'invoice_id' => $inv->id,
            'subtotal' => 5000,
            'total_paid' => 5000,
            'payment_date' => '2026-12-04',
        ]);
        Paymentmethoditem::create([
            'user_id' => $this->cashierWithoutPos->id,
            'customer_id' => 1,
            'payment_id' => $p1->id,
            'paymentmethod_id' => 2,
            'invoice_type' => Invoice::class,
            'invoice_id' => $inv->id,
            'amount' => 5000,
            'payment_date' => '2026-12-04',
        ]);

        $res1 = $service->matchPayment($p1->id);
        $this->assertFalse($res1['eligible']);
        $this->assertFalse($res1['all_matched']);

        // Cashier WITH POS paying Cash (1)
        $p2 = Payment::create([
            'user_id' => $this->cashierWithPos->id,
            'customer_id' => 1,
            'invoice_number' => 'INV-1002',
            'invoice_type' => Invoice::class,
            'invoice_id' => $inv->id,
            'subtotal' => 5000,
            'total_paid' => 5000,
            'payment_date' => '2026-12-04',
        ]);
        Paymentmethoditem::create([
            'user_id' => $this->cashierWithPos->id,
            'customer_id' => 1,
            'payment_id' => $p2->id,
            'paymentmethod_id' => 1,
            'invoice_type' => Invoice::class,
            'invoice_id' => $inv->id,
            'amount' => 5000,
            'payment_date' => '2026-12-04',
        ]);

        $res2 = $service->matchPayment($p2->id);
        $this->assertFalse($res2['eligible']);
        $this->assertFalse($res2['all_matched']);
    }

    public function test_kafka_ingest_reverse_matches_split_payment_and_shows_in_account_reconciliation_analysis(): void
    {
        $bank = BankAccount::create([
            'bank_id' => 1,
            'account_number' => '1234567890',
            'account_name' => 'OPay Transfer Bank',
            'status' => true,
        ]);

        $inv = Invoice::create([
            'invoice_number' => 'INV-SPLIT-1',
            'department' => 'retail',
            'customer_id' => 1,
        ]);

        // Split payment: Cash 3,000 + Transfer 12,000
        $payment = Payment::create([
            'user_id' => $this->cashierWithPos->id,
            'customer_id' => 1,
            'invoice_number' => 'INV-SPLIT-1',
            'invoice_type' => Invoice::class,
            'invoice_id' => $inv->id,
            'subtotal' => 15000,
            'total_paid' => 15000,
            'payment_date' => '2026-12-04',
            'department' => 'retail',
        ]);

        Paymentmethoditem::create([
            'user_id' => $this->cashierWithPos->id,
            'customer_id' => 1,
            'payment_id' => $payment->id,
            'paymentmethod_id' => 1,
            'invoice_type' => Invoice::class,
            'invoice_id' => $inv->id,
            'amount' => 3000,
            'payment_date' => '2026-12-04',
            'department' => 'retail',
        ]);

        $transferItem = Paymentmethoditem::create([
            'user_id' => $this->cashierWithPos->id,
            'customer_id' => 1,
            'payment_id' => $payment->id,
            'paymentmethod_id' => 2,
            'invoice_type' => Invoice::class,
            'invoice_id' => $inv->id,
            'amount' => 12000,
            'bank_account_id' => $bank->id,
            'payment_date' => '2026-12-04',
            'department' => 'retail',
        ]);

        // Simulate OPay TN transaction arriving via Kafka 5 seconds later
        $tn = ProcessOpayTnTransactionService::handle([
            'action' => KafkaAction::OPAY_TN_TRANSACTION,
            'transaction' => [
                'pay_no' => 'PAYNO-SPLIT-12000',
                'sn' => 'SN-POS-001',
                'tn' => '6152950011',
                'status' => 'SUCCESS',
                'amount' => 12000.00,
                'sender_name' => 'ADA OBI',
                'sender_bank' => 'GTBank',
                'completed_time' => now()->addSeconds(5)->format('Y-m-d H:i:s'),
            ],
        ]);

        $this->assertNotNull($tn);
        $tn->refresh();
        $this->assertSame($transferItem->id, $tn->matched_payment_method_item_id);
        $this->assertSame($payment->id, $tn->matched_payment_id);
        $this->assertSame(Invoice::class, $tn->matched_invoice_type);
        $this->assertSame($inv->id, $tn->matched_invoice_id);
        $this->assertSame('high', $tn->match_confidence);

        // Verify Account Reconciliation View Analysis includes the linked OPay TN record
        $reconciliation = app(DailyReconciliationService::class);
        $analysis = $reconciliation->getAccountAnalysis('2026-12-04', 'all', null, 'bank:' . $bank->id);

        $this->assertCount(1, $analysis['items']);
        $this->assertNotNull($analysis['items'][0]['opay_tn']);
        $this->assertSame('PAYNO-SPLIT-12000', $analysis['items'][0]['opay_tn']['pay_no']);
        $this->assertSame('ADA OBI', $analysis['items'][0]['opay_tn']['sender_name']);
        $this->assertSame('GTBank', $analysis['items'][0]['opay_tn']['sender_bank']);
    }

    public function test_background_retry_job_matches_credit_payment_pos_when_tn_arrives_later(): void
    {
        Queue::fake();

        $creditLog = Creditpaymentlog::create([
            'credit_number' => 'CR-9001',
            'department' => 'wholesales',
            'customer_id' => 1,
        ]);

        $payment = Payment::create([
            'user_id' => $this->cashierWithPos->id,
            'customer_id' => 1,
            'invoice_number' => 'CR-9001',
            'invoice_type' => Creditpaymentlog::class,
            'invoice_id' => $creditLog->id,
            'subtotal' => 25000,
            'total_paid' => 25000,
            'payment_date' => '2026-12-04',
            'department' => 'wholesales',
        ]);

        $posItem = Paymentmethoditem::create([
            'user_id' => $this->cashierWithPos->id,
            'customer_id' => 1,
            'payment_id' => $payment->id,
            'paymentmethod_id' => 3,
            'invoice_type' => Creditpaymentlog::class,
            'invoice_id' => $creditLog->id,
            'amount' => 25000,
            'payment_date' => '2026-12-04',
            'department' => 'wholesales',
        ]);

        // Attempt 1 before TN arrives -> dispatches attempt 2
        (new MatchOpayTnTransactionJob($payment->id, 1))->handle(app(OpayTnPredictionService::class));
        Queue::assertPushed(MatchOpayTnTransactionJob::class, fn ($job) => $job->paymentId === $payment->id && $job->attempt === 2);

        // Now TN arrives directly in DB (without calling service yet)
        $tn = OpayTnTransaction::create([
            'pos_id' => $this->pos->id,
            'user_id' => $this->cashierWithPos->id,
            'pay_no' => 'PAYNO-CREDIT-25000',
            'sn' => 'SN-POS-001',
            'tn' => '6152950011',
            'status' => 'SUCCESS',
            'amount' => 25000,
            'completed_time' => now()->addSeconds(15)->format('Y-m-d H:i:s'),
        ]);

        // Attempt 2 runs -> matches!
        (new MatchOpayTnTransactionJob($payment->id, 2))->handle(app(OpayTnPredictionService::class));

        $tn->refresh();
        $this->assertSame($posItem->id, $tn->matched_payment_method_item_id);
        $this->assertSame(Creditpaymentlog::class, $tn->matched_invoice_type);
        $this->assertSame($creditLog->id, $tn->matched_invoice_id);
    }
}
