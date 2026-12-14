<?php

namespace Tests\Feature;

use App\Livewire\StockTransfer\StockTransferComponent;
use App\Models\Stock;
use App\Models\Stockbatch;
use App\Models\Stocktransfer;
use App\Models\Stocktransferitem;
use App\Models\User;
use App\Repositories\StockTransferRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class StockTransferModuleTest extends TestCase
{
    protected User $user;
    protected int $draftStatusId;
    protected int $approvedStatusId;

    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';

        if (! is_writable($app->storagePath())) {
            $tmpStorage = '/tmp/psgdc-kafka-stock-transfer-test-storage';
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
        config()->set('app.sync_with_online', 0);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedBigInteger('department_id')->default(1);
            $table->unsignedBigInteger('usergroup_id')->default(1);
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('usergroups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usergroup_id');
            $table->unsignedBigInteger('task_id');
            $table->timestamps();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('module_id')->default(1);
            $table->string('name');
            $table->string('route')->nullable();
            $table->timestamps();
        });

        Schema::create('stockbincards', function (Blueprint $table) {
            $table->id();
            $table->string('bin_card_type')->nullable();
            $table->date('bin_card_date')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->decimal('in_qty', 20, 2)->default(0);
            $table->decimal('out_qty', 20, 2)->default(0);
            $table->unsignedBigInteger('stockbatch_id')->nullable();
            $table->unsignedBigInteger('stock_id')->nullable();
            $table->string('to_department')->nullable();
            $table->string('from_department')->nullable();
            $table->unsignedBigInteger('stocktransfer_id')->nullable();
            $table->string('comment')->nullable();
            $table->decimal('balance', 20, 2)->default(0);
            $table->decimal('department_balance', 20, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('batchstocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_id')->nullable();
            $table->unsignedBigInteger('stockbatch_id')->nullable();
            $table->decimal('quantity', 20, 2)->default(0);
            $table->unsignedBigInteger('quantity_user_id')->nullable();
            $table->decimal('wholsale', 20, 2)->default(0);
            $table->unsignedBigInteger('wholsale_user_id')->nullable();
            $table->decimal('wholesales', 20, 2)->default(0);
            $table->unsignedBigInteger('wholesales_user_id')->nullable();
            $table->decimal('bulksales', 20, 2)->default(0);
            $table->unsignedBigInteger('bulksales_user_id')->nullable();
            $table->decimal('retail', 20, 2)->default(0);
            $table->unsignedBigInteger('retail_user_id')->nullable();
            $table->decimal('retail_store', 20, 2)->default(0);
            $table->unsignedBigInteger('retail_store_user_id')->nullable();
            $table->boolean('batched')->default(false);
            $table->timestamps();
        });

        Schema::create('promotion_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_id');
            $table->unsignedBigInteger('status_id')->nullable();
            $table->decimal('whole_price', 20, 2)->nullable();
            $table->decimal('retail_price', 20, 2)->nullable();
            $table->decimal('bulk_price', 20, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('label')->nullable();
            $table->string('quantity_column')->nullable();
            $table->string('price_column')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('stocks', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('location')->nullable();
            $table->integer('box')->default(10);
            $table->decimal('whole_price', 20, 2)->default(1000);
            $table->decimal('retail_price', 20, 2)->default(120);
            $table->decimal('bulk_price', 20, 2)->default(950);
            $table->decimal('cost_price', 20, 2)->default(800);
            $table->decimal('retail_cost_price', 20, 2)->default(80);
            $table->decimal('quantity', 20, 2)->default(0);
            $table->decimal('wholesales', 20, 2)->default(0);
            $table->decimal('bulksales', 20, 2)->default(0);
            $table->decimal('retail', 20, 2)->default(0);
            $table->decimal('retail_store', 20, 2)->default(0);
            $table->unsignedBigInteger('batched')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
        });

        Schema::create('stockbatches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_id');
            $table->date('expiry_date')->nullable();
            $table->decimal('quantity', 20, 2)->default(0);
            $table->decimal('wholesales', 20, 2)->default(0);
            $table->decimal('bulksales', 20, 2)->default(0);
            $table->decimal('retail', 20, 2)->default(0);
            $table->decimal('retail_store', 20, 2)->default(0);
            $table->decimal('retail_cost_price', 20, 2)->default(0);
            $table->decimal('cost_price', 20, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('stocktransfers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('from')->nullable();
            $table->string('to')->nullable();
            $table->unsignedBigInteger('status_id')->nullable();
            $table->date('transfer_date')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('stocktransferitems', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stocktransfer_id');
            $table->unsignedBigInteger('stock_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('stockbatch_id')->nullable();
            $table->decimal('quantity', 20, 2)->default(0);
            $table->decimal('rem_quantity', 20, 2)->default(0);
            $table->decimal('selling_price', 20, 2)->default(0);
            $table->decimal('cost_price', 20, 2)->default(0);
            $table->string('location')->nullable();
            $table->date('transfer_date')->nullable();
            $table->timestamps();
        });

        Cache::flush();

        $this->draftStatusId = DB::table('statuses')->insertGetId(['name' => 'Draft']);
        $this->approvedStatusId = DB::table('statuses')->insertGetId(['name' => 'Approved']);
        DB::table('usergroups')->insert(['id' => 1, 'name' => 'Admin']);

        DB::table('departments')->insert([
            ['id' => 1, 'name' => 'Main Store', 'label' => 'Main Store', 'quantity_column' => 'quantity', 'price_column' => 'whole_price', 'status' => 1],
            ['id' => 2, 'name' => 'Wholesales', 'label' => 'Wholesales', 'quantity_column' => 'wholesales', 'price_column' => 'whole_price', 'status' => 1],
            ['id' => 4, 'name' => 'Retail', 'label' => 'Retail', 'quantity_column' => 'retail', 'price_column' => 'retail_price', 'status' => 1],
            ['id' => 5, 'name' => 'Retail Store', 'label' => 'Retail Store', 'quantity_column' => 'retail_store', 'price_column' => 'retail_price', 'status' => 1],
        ]);

        $this->user = User::create([
            'name' => 'Transfer Tester',
            'email' => 'transfer@example.com',
            'password' => bcrypt('secret'),
        ]);

        $this->actingAs($this->user);
        Gate::before(fn () => true);
        Queue::fake();
    }

    public function test_component_handles_validation_error_item_removal_and_completion_without_synthesizer_or_type_error(): void
    {
        $stockA = Stock::create([
            'name' => 'Amoxicillin',
            'location' => 'A1',
            'box' => 10,
            'whole_price' => 1000,
            'cost_price' => 800,
            'quantity' => 5,
        ]);
        Stockbatch::create([
            'stock_id' => $stockA->id,
            'expiry_date' => '2027-01-01',
            'quantity' => 5,
        ]);

        $stockB = Stock::create([
            'name' => 'Paracetamol',
            'location' => 'B2',
            'box' => 10,
            'whole_price' => 500,
            'cost_price' => 400,
            'quantity' => 2,
        ]);
        Stockbatch::create([
            'stock_id' => $stockB->id,
            'expiry_date' => '2027-01-01',
            'quantity' => 2,
        ]);

        $component = Livewire::test(StockTransferComponent::class, [
            'stocktransfer' => new Stocktransfer(),
            'from' => 'quantity',
            'to' => 'wholesales',
        ]);

        // Submit with an insufficient item (stockB qty 10 > 2) -> must NOT throw TypeError
        $component->set('data.stocktransferitems', [
            ['stock_id' => $stockA->id, 'name' => 'Amoxicillin', 'quantity' => 3],
            ['stock_id' => $stockB->id, 'name' => 'Paracetamol', 'quantity' => 10],
        ])->call('completeTransfer')->assertReturned([
            'errors' => [$stockB->id => 'Insufficient quantity for Paracetamol Available qty is 2'],
            'status' => false,
        ]);

        // Remove stockB and re-submit -> must NOT throw "No synthesizer found for key: []"
        $component->set('data.stocktransferitems', [
            ['stock_id' => $stockA->id, 'name' => 'Amoxicillin', 'quantity' => 3],
        ])->call('completeTransfer')->assertReturned(['status' => true]);

        $stockA->refresh();
        $this->assertSame(2.0, (float) $stockA->quantity);
        $this->assertSame(3.0, (float) $stockA->wholesales);
    }

    public function test_repository_complete_deduplicates_same_stock_rows_and_converts_retail_store(): void
    {
        $stock = Stock::create([
            'name' => 'Vitamin C',
            'location' => 'C1',
            'box' => 12,
            'whole_price' => 1200,
            'cost_price' => 900,
            'quantity' => 10,
        ]);

        Stockbatch::create([
            'stock_id' => $stock->id,
            'expiry_date' => '2027-06-01',
            'quantity' => 10,
        ]);

        $transfer = Stocktransfer::create([
            'user_id' => $this->user->id,
            'from' => 'quantity',
            'to' => 'retail_store',
            'status_id' => $this->draftStatusId,
            'transfer_date' => '2026-12-04',
        ]);

        // Two rows for the same stock_id (2 + 3 = 5 boxes)
        Stocktransferitem::create([
            'stocktransfer_id' => $transfer->id,
            'stock_id' => $stock->id,
            'user_id' => $this->user->id,
            'quantity' => 2,
            'selling_price' => 1200,
            'cost_price' => 900,
        ]);
        Stocktransferitem::create([
            'stocktransfer_id' => $transfer->id,
            'stock_id' => $stock->id,
            'user_id' => $this->user->id,
            'quantity' => 3,
            'selling_price' => 1200,
            'cost_price' => 900,
        ]);

        $repo = new StockTransferRepository();
        $result = $repo->complete($transfer);

        $this->assertInstanceOf(Stocktransfer::class, $result);
        $this->assertSame($this->approvedStatusId, (int) $result->status_id);

        $stock->refresh();
        // Exactly 5 boxes deducted (not 10!), and 5 * 12 = 60 units added to retail_store
        $this->assertSame(5.0, (float) $stock->quantity);
        $this->assertSame(60.0, (float) $stock->retail_store);
        $this->assertSame(1, $result->stocktransferitems()->count());
        $this->assertSame(5.0, (float) $result->stocktransferitems()->first()->quantity);
        $this->assertSame(60.0, (float) DB::table('stockbincards')->where('stocktransfer_id', $transfer->id)->where('bin_card_type', 'APP//RECEIVED')->value('in_qty'));

        // Delete removes items too
        $repo->delete($result);
        $this->assertSame(0, Stocktransferitem::where('stocktransfer_id', $transfer->id)->count());
    }
}
