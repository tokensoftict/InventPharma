<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class StockImageReconcileApiTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = '/api/v1/stocks/requeue-missing-images';

    private string $tempRelPath;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.invoice_api.key' => null]);

        $this->tempRelPath = 'products/images/test_reconcile_' . uniqid() . '.jpg';
        $fullPath = public_path($this->tempRelPath);
        File::ensureDirectoryExists(dirname($fullPath));
        File::put($fullPath, 'fake-jpg-content');
    }

    protected function tearDown(): void
    {
        $fullPath = public_path($this->tempRelPath);
        if (File::exists($fullPath)) {
            File::delete($fullPath);
        }

        parent::tearDown();
    }

    private function createStock(array $overrides = []): int
    {
        return DB::table('stocks')->insertGetId(array_merge([
            'name' => 'RECONCILE TEST ' . uniqid(),
            'whole_price' => 1000,
            'retail_price' => 1200,
            'wholesales' => 10,
            'retail' => 10,
            'carton' => 1,
            'box' => 1,
            'status' => 1,
            'image_path' => $this->tempRelPath,
            'image_uploaded' => 1,
            'created_at' => now()->subHours(2),
            'updated_at' => now()->subHours(2),
        ], $overrides));
    }

    public function test_requeues_eligible_stocks_and_reports_skipped_reasons(): void
    {
        $eligible = $this->createStock(['image_uploaded' => 1, 'updated_at' => now()->subHours(2)]);
        $failedPrev = $this->createStock(['image_uploaded' => 2, 'updated_at' => now()->subHours(2)]);
        $alreadyQueued = $this->createStock(['image_uploaded' => 0, 'updated_at' => now()->subHours(2)]);
        $inCooldown = $this->createStock(['image_uploaded' => 1, 'updated_at' => now()->subMinutes(5)]);
        $missingFile = $this->createStock(['image_path' => 'products/images/does_not_exist_' . uniqid() . '.jpg']);
        $noPath = $this->createStock(['image_path' => null]);

        $response = $this->postJson(self::URL, [
            'local_stock_ids' => [$eligible, $failedPrev, $alreadyQueued, $inCooldown, $missingFile, $noPath],
            'cooldown_minutes' => 20,
        ]);

        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('dry_run', false)
            ->assertJsonPath('data.requested', 6)
            ->assertJsonPath('data.found_with_path', 5)
            ->assertJsonPath('data.missing_local_file', 1)
            ->assertJsonPath('data.already_queued', 1)
            ->assertJsonPath('data.skipped_cooldown', 1)
            ->assertJsonPath('data.requeued', 2);

        $this->assertSame(0, (int) DB::table('stocks')->where('id', $eligible)->value('image_uploaded'));
        $this->assertSame(0, (int) DB::table('stocks')->where('id', $failedPrev)->value('image_uploaded'));
        $this->assertSame(1, (int) DB::table('stocks')->where('id', $inCooldown)->value('image_uploaded'));
    }

    public function test_dry_run_does_not_modify_database(): void
    {
        $eligible = $this->createStock(['image_uploaded' => 1, 'updated_at' => now()->subHours(2)]);

        $this->postJson(self::URL, [
            'local_stock_ids' => [$eligible],
            'dry_run' => true,
        ])->assertOk()
            ->assertJsonPath('dry_run', true)
            ->assertJsonPath('data.requeued', 1);

        $this->assertSame(1, (int) DB::table('stocks')->where('id', $eligible)->value('image_uploaded'));
    }

    public function test_requires_api_key_when_configured(): void
    {
        config(['services.invoice_api.key' => 'tunnel-secret']);

        $this->postJson(self::URL, ['local_stock_ids' => [1]])->assertStatus(401);

        $this->withHeaders(['X-API-KEY' => 'tunnel-secret'])
            ->postJson(self::URL, ['local_stock_ids' => [999999999]])
            ->assertOk()
            ->assertJsonPath('data.requeued', 0);
    }
}
