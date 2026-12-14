<?php

namespace Tests\Feature;

use App\Enums\KafkaAction;
use App\Enums\KafkaTopics;
use App\Livewire\Settings\OpayPos\OpayPosComponent;
use App\Models\OpayPaymentLog;
use App\Models\OpayPosTerminal;
use App\Models\OpayTnTransaction;
use App\Models\User;
use App\Services\Online\ProcessOpayTnTransactionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\ConsumedMessage;
use Junges\Kafka\Message\Message;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class OpayPosAndTnTransactionTest extends TestCase
{
    protected User $userA;
    protected User $userB;

    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';

        if (! is_writable($app->storagePath())) {
            $tmpStorage = '/tmp/psgdc-kafka-opay-pos-test-storage';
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
            'app.sync_with_online' => 1,
            'app.KAFKA_STATUS' => true,
        ]);
        \DB::purge('sqlite');
        \DB::reconnect('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number')->nullable();
            $table->timestamps();
        });

        Schema::create('opay_payment_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('order_no', 64)->nullable();
            $table->string('order_number', 64)->nullable();
            $table->string('transaction_number', 64)->nullable();
            $table->decimal('amount', 20, 2)->default(0);
            $table->unsignedBigInteger('amount_kobo')->default(0);
            $table->string('status', 32)->nullable();
            $table->timestamps();
        });

        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_03_180000_create_opay_pos_terminals_table.php',
        ]);
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_03_180001_create_opay_tn_transactions_table.php',
        ]);
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_04_124000_add_is_cashier_to_users_table.php',
        ]);
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_04_134500_make_user_id_nullable_on_opay_pos_terminals_table.php',
        ]);

        \Junges\Kafka\Facades\Kafka::fake();

        $this->userA = new User();
        $this->userA->forceFill(['name' => 'Cashier Alice', 'email' => 'alice@test.local', 'status' => 1, 'is_cashier' => true])->save();

        $this->userB = new User();
        $this->userB->forceFill(['name' => 'Cashier Bob', 'email' => 'bob@test.local', 'status' => 1, 'is_cashier' => true])->save();

        $nonCashier = new User();
        $nonCashier->forceFill(['name' => 'Store Manager', 'email' => 'manager@test.local', 'status' => 1, 'is_cashier' => false])->save();
    }

    public function test_pos_routes_have_no_delete_route_and_model_forbids_deletion(): void
    {
        $this->assertTrue(Route::has('opay_pos.index'));
        $this->assertTrue(Route::has('opay_pos.create'));
        $this->assertTrue(Route::has('opay_pos.update'));
        $this->assertTrue(Route::has('opay_pos.toggle'));
        $this->assertFalse(Route::has('opay_pos.destroy'));

        Kafka::fake();

        $pos = OpayPosTerminal::create([
            'name' => 'Front Desk POS 1',
            'merchant_id' => '256622040884148',
            'sn' => 'POS-SN-001',
            'tn' => '6123456789',
            'user_id' => $this->userA->id,
            'status' => true,
        ]);

        $this->expectException(LogicException::class);
        $pos->delete();
    }

    public function test_crud_component_validates_creates_updates_toggles_and_syncs_via_kafka(): void
    {
        Kafka::fake();

        // Validation rejects bad TN, missing user, and non-cashier user
        $nonCashierId = User::where('name', 'Store Manager')->value('id');
        Livewire::test(OpayPosComponent::class)
            ->call('new')
            ->assertSee('Cashier Alice')
            ->assertDontSee('Store Manager')
            ->set('formData.name', 'POS 1')
            ->set('formData.merchant_id', '256622040884148')
            ->set('formData.sn', 'SN-100')
            ->set('formData.tn', '12345')
            ->set('formData.user_id', $nonCashierId)
            ->call('save')
            ->assertHasErrors(['formData.tn', 'formData.user_id']);

        // Valid creation publishes CREATE_OPAY_POS on GENERAL
        Livewire::test(OpayPosComponent::class)
            ->call('new')
            ->set('formData.name', 'POS 1')
            ->set('formData.merchant_id', '256622040884148')
            ->set('formData.sn', 'SN-100')
            ->set('formData.tn', '6123456789')
            ->set('formData.user_id', $this->userA->id)
            ->call('save')
            ->assertHasNoErrors();

        $pos = OpayPosTerminal::firstOrFail();
        $this->assertSame($this->userA->id, $pos->user_id);
        $this->assertTrue($pos->status);

        Kafka::assertPublishedOn(
            KafkaTopics::GENERAL,
            null,
            fn (Message $m): bool => ($m->getBody()['action'] ?? null) === KafkaAction::CREATE_OPAY_POS
                && ($m->getBody()[0]['data']['sn'] ?? null) === 'SN-100'
                && ($m->getBody()[0]['data']['local_user_id'] ?? null) === $this->userA->id
        );

        // Toggle disables and pushes UPDATE_OPAY_POS
        Livewire::test(OpayPosComponent::class)
            ->call('toggle', $pos->id);

        $this->assertFalse($pos->fresh()->status);

        Kafka::assertPublishedOn(
            KafkaTopics::GENERAL,
            null,
            fn (Message $m): bool => ($m->getBody()['action'] ?? null) === KafkaAction::UPDATE_OPAY_POS
                && ($m->getBody()[0]['data']['status'] ?? null) === 0
        );

        // Reassigning user updates and pushes UPDATE_OPAY_POS
        Livewire::test(OpayPosComponent::class)
            ->call('edit', $pos->id)
            ->set('formData.user_id', $this->userB->id)
            ->call('update', $pos->id)
            ->assertHasNoErrors();

        $this->assertSame($this->userB->id, $pos->fresh()->user_id);

        // Detach cashier clears user_id and pushes UPDATE_OPAY_POS with local_user_id = null
        Livewire::test(OpayPosComponent::class)
            ->call('detachCashier', $pos->id)
            ->assertHasNoErrors();

        $this->assertNull($pos->fresh()->user_id);

        Kafka::assertPublishedOn(
            KafkaTopics::GENERAL,
            null,
            fn (Message $m): bool => ($m->getBody()['action'] ?? null) === KafkaAction::UPDATE_OPAY_POS
                && array_key_exists('local_user_id', $m->getBody()[0]['data'] ?? [])
                && $m->getBody()[0]['data']['local_user_id'] === null
        );

        // Sync command pushes all terminals
        $this->artisan('app:sync-opay-pos')->assertSuccessful();
    }

    public function test_tn_transaction_consumer_preserves_pos_and_user_snapshot_even_if_pos_is_reassigned(): void
    {
        Kafka::fake();

        $pos = OpayPosTerminal::create([
            'name' => 'Pharmacy POS',
            'merchant_id' => '256622040884148',
            'sn' => 'POS-SN-999',
            'tn' => '6999888777',
            'user_id' => $this->userA->id,
            'status' => true,
        ]);

        $invoiceId = \DB::table('invoices')->insertGetId([
            'invoice_number' => 'INV-999',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $paymentLog = OpayPaymentLog::create([
            'invoice_id' => $invoiceId,
            'order_no' => 'MERCHANT-ORD-999',
            'amount' => 5000.00,
            'amount_kobo' => 500000,
            'status' => 'SUCCESS',
        ]);

        Kafka::shouldReceiveMessages([
            new ConsumedMessage(
                topicName: KafkaTopics::OPAY_KAFKA_TOPIC,
                partition: 0,
                headers: ['action' => KafkaAction::OPAY_TN_TRANSACTION],
                body: [
                    'action' => KafkaAction::OPAY_TN_TRANSACTION,
                    'transaction' => [
                        'mystore_tn_transaction_id' => 11,
                        'pos_local_id' => $pos->id,
                        'local_user_id' => $this->userA->id,
                        'pay_no' => '202612031234567890',
                        'order_no' => '202612031234567891',
                        'out_order_no' => 'MERCHANT-ORD-999',
                        'head_merchant_id' => '256622040884147',
                        'merchant_id' => '256622040884148',
                        'sn' => 'POS-SN-999',
                        'tn' => '6999888777',
                        'status' => 'SUCCESS',
                        'amount' => '5000.00',
                        'currency' => 'NGN',
                        'sender_name' => 'John Customer',
                        'sender_bank' => 'OPay',
                        'rrn' => 'RRN-999',
                        'raw_payload' => ['payNo' => '202612031234567890'],
                    ],
                ],
                key: 'PSGDC',
                offset: 0,
                timestamp: time(),
            ),
        ]);

        $this->artisan('kafka:consume-opay-webhooks')->assertSuccessful();

        $tx = OpayTnTransaction::where('pay_no', '202612031234567890')->firstOrFail();
        $this->assertSame($pos->id, $tx->pos_id);
        $this->assertSame($this->userA->id, $tx->user_id);
        $this->assertSame($paymentLog->id, $tx->opay_payment_log_id);
        $this->assertSame($invoiceId, $tx->invoice_id);
        $this->assertSame(5000.0, $tx->amount);

        // Reassign POS to userB and replay the same transaction -> historical user_id stays userA
        $pos->update(['user_id' => $this->userB->id]);

        ProcessOpayTnTransactionService::handle([
            'action' => KafkaAction::OPAY_TN_TRANSACTION,
            'transaction' => [
                'pos_local_id' => $pos->id,
                'local_user_id' => $this->userB->id,
                'pay_no' => '202612031234567890',
                'amount' => '5000.00',
            ],
        ]);

        $this->assertSame(1, OpayTnTransaction::count());
        $this->assertSame($this->userA->id, $tx->fresh()->user_id);
    }
}
