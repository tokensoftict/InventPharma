<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Stock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;

/**
 * Re-queues local stock images for upload to Contabo and Kafka sync to mystore.
 *
 * Called by mystore (via the Cloudflare tunnel) with the `local_stock_id`s of
 * products that currently have no image in mystore.
 */
class StockImageReconcileController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'local_stock_ids' => 'required|array|min:1|max:1000',
            'local_stock_ids.*' => 'integer|min:1',
            'dry_run' => 'nullable|boolean',
            'cooldown_minutes' => 'nullable|integer|min:0|max:1440',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'The request payload failed structural validation.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $ids = array_values(array_unique(array_map('intval', (array) $request->input('local_stock_ids', []))));
        $dryRun = $request->boolean('dry_run', false);
        $cooldownMinutes = (int) $request->input('cooldown_minutes', 20);
        $cooldownCutoff = $cooldownMinutes > 0 ? now()->subMinutes($cooldownMinutes) : null;

        $stocks = Stock::query()
            ->whereIn('id', $ids)
            ->whereNotNull('image_path')
            ->where('image_path', '!=', '')
            ->get(['id', 'image_path', 'image_uploaded', 'updated_at']);

        $missingLocalFile = 0;
        $alreadyQueued = 0;
        $skippedCooldown = 0;
        $toRequeue = [];

        foreach ($stocks as $stock) {
            $rawPath = (string) $stock->getRawOriginal('image_path');
            if ($rawPath === '' || !File::exists(public_path($rawPath))) {
                $missingLocalFile++;
                continue;
            }

            if ((int) $stock->image_uploaded === 0) {
                $alreadyQueued++;
                continue;
            }

            if ($cooldownCutoff && $stock->updated_at && $stock->updated_at->gt($cooldownCutoff)) {
                $skippedCooldown++;
                continue;
            }

            $toRequeue[] = (int) $stock->id;
        }

        if (!$dryRun && !empty($toRequeue)) {
            Stock::query()
                ->whereIn('id', $toRequeue)
                ->update([
                    'image_uploaded' => 0,
                    'updated_at' => now(),
                ]);
        }

        return response()->json([
            'status' => true,
            'dry_run' => $dryRun,
            'message' => $dryRun
                ? 'Dry run completed.'
                : 'Missing stock images queued for upload.',
            'data' => [
                'requested' => count($ids),
                'found_with_path' => $stocks->count(),
                'missing_local_file' => $missingLocalFile,
                'already_queued' => $alreadyQueued,
                'skipped_cooldown' => $skippedCooldown,
                'requeued' => count($toRequeue),
            ],
        ]);
    }
}
