<?php

namespace Tests\Feature;

use App\Models\Customer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomerPurchaseSummaryApiTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = '/api/v1/customer/purchase-summary';

    protected int $customerId;
    protected string $phone;
    protected int $invoiceSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.invoice_api.key' => null]);

        $this->phone = '0809' . random_int(1000000, 9999999);
        $this->customerId = DB::table('customers')->insertGetId([
            'firstname' => 'Summary',
            'lastname' => 'Test',
            'phone_number' => $this->phone,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function invoice(array $overrides = []): void
    {
        $this->invoiceSeq++;

        DB::table('invoices')->insert(array_merge([
            'invoice_number' => (int) (now()->format('U') . random_int(100, 999) . $this->invoiceSeq),
            'customer_id' => $this->customerId,
            'department' => 'wholesales',
            'in_department' => 'wholesales',
            'status_id' => status('Complete'),
            'sub_total' => 1000,
            'total_amount_paid' => 1000,
            'total_profit' => 0,
            'total_cost' => 0,
            'vat' => 0,
            'vat_amount' => 0,
            'invoice_date' => '2026-11-15',
            'sales_time' => '10:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function summary(array $payload = [])
    {
        return $this->postJson(self::URL, array_merge([
            'customer_id' => $this->customerId,
            'from_date' => '2026-11-01',
            'to_date' => '2026-11-30',
        ], $payload));
    }

    public function test_counts_paid_complete_and_dispatched_only(): void
    {
        $this->invoice(['status_id' => status('Paid'), 'sub_total' => 100]);
        $this->invoice(['status_id' => status('Complete'), 'sub_total' => 200]);
        $this->invoice(['status_id' => status('Dispatched'), 'sub_total' => 300]);
        $this->invoice(['status_id' => status('Draft'), 'sub_total' => 5000]);
        $this->invoice(['status_id' => status('Deleted'), 'sub_total' => 7000]);

        $this->summary()
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('data.total', 600)
            ->assertJsonPath('data.invoice_count', 3);
    }

    public function test_respects_window_including_boundary_days(): void
    {
        $this->invoice(['invoice_date' => '2026-10-31', 'sub_total' => 999]);
        $this->invoice(['invoice_date' => '2026-11-01', 'sub_total' => 100]);
        $this->invoice(['invoice_date' => '2026-11-30', 'sub_total' => 200]);
        $this->invoice(['invoice_date' => '2026-12-01', 'sub_total' => 999]);

        $this->summary()->assertOk()->assertJsonPath('data.total', 300);
    }

    public function test_splits_in_store_and_online_and_ignores_stock_exchange(): void
    {
        $this->invoice(['sub_total' => 400]);
        $this->invoice(['sub_total' => 600, 'onliner_order_id' => 98765]);
        $this->invoice(['sub_total' => 5000, 'is_stock_exchange' => true, 'invoice_type' => 'stock_exchange']);

        $this->summary()
            ->assertOk()
            ->assertJsonPath('data.total', 1000)
            ->assertJsonPath('data.in_store_total', 400)
            ->assertJsonPath('data.online_total', 600);
    }

    public function test_filters_by_department(): void
    {
        $this->invoice(['in_department' => 'wholesales', 'sub_total' => 100]);
        $this->invoice(['in_department' => 'bulksales', 'sub_total' => 200]);
        $this->invoice(['in_department' => 'retail', 'sub_total' => 400]);

        $this->summary(['departments' => ['wholesales', 'bulksales']])
            ->assertOk()->assertJsonPath('data.total', 300);

        $this->summary(['departments' => ['retail']])
            ->assertOk()->assertJsonPath('data.total', 400);
    }

    public function test_resolves_customer_by_phone_when_id_missing(): void
    {
        $this->invoice(['sub_total' => 250]);

        $this->postJson(self::URL, [
            'phone_number' => $this->phone,
            'from_date' => '2026-11-01',
            'to_date' => '2026-11-30',
        ])->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('data.customer_id', $this->customerId)
            ->assertJsonPath('data.total', 250);
    }

    public function test_unknown_customer_returns_zero(): void
    {
        $this->postJson(self::URL, [
            'customer_id' => 999999999,
            'from_date' => '2026-11-01',
            'to_date' => '2026-11-30',
        ])->assertOk()
            ->assertJsonPath('found', false)
            ->assertJsonPath('data.total', 0);
    }

    public function test_rejects_invalid_payload(): void
    {
        $this->postJson(self::URL, ['from_date' => '2026-11-30', 'to_date' => '2026-11-01'])
            ->assertStatus(422)
            ->assertJsonPath('status', false);
    }

    public function test_requires_api_key_when_configured(): void
    {
        config(['services.invoice_api.key' => 'secret-key']);

        $this->summary()->assertStatus(401);
        $this->withHeaders(['X-API-KEY' => 'wrong-key'])->postJson(self::URL, [])->assertStatus(401);

        $this->withHeaders(['X-API-KEY' => 'secret-key'])
            ->postJson(self::URL, [
                'customer_id' => $this->customerId,
                'from_date' => '2026-11-01',
                'to_date' => '2026-11-30',
            ])->assertOk();
    }
}
