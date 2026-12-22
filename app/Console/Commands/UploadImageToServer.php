<?php

namespace App\Console\Commands;

use App\Enums\KafkaAction;
use App\Enums\KafkaTopics;
use App\Jobs\PushDataServer;
use App\Models\Stock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

class UploadImageToServer extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'uploadproduct:image
                            {--limit=25 : Maximum number of images to process per run}
                            {--retry-failed : Also retry images previously marked as failed (image_uploaded = 2)}
                            {--skip-existing : Skip re-uploading to Contabo if the file already exists and only dispatch Kafka}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Upload Product Images to Server (Contabo Bucket) and sync to mystore via Kafka';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $limit = max(1, (int) $this->option('limit'));
        $statuses = $this->option('retry-failed') ? [0, 2] : [0];
        $skipExisting = (bool) $this->option('skip-existing');

        $stockImages = Stock::query()
            ->whereIn('image_uploaded', $statuses)
            ->whereNotNull('image_path')
            ->where('image_path', '!=', '')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($stockImages->isEmpty()) {
            $this->info('No images to upload.');
            return Command::SUCCESS;
        }

        $uploadedCount = 0;
        $failedCount = 0;

        foreach ($stockImages as $stockImage) {
            $rawPath = (string) $stockImage->getRawOriginal('image_path');
            $imagePath = public_path($rawPath);

            if ($rawPath === '' || !File::exists($imagePath)) {
                $this->error('File does not exist: ' . $imagePath);
                $stockImage->image_uploaded = 2; // Error state
                $stockImage->saveQuietly();
                $failedCount++;
                continue;
            }

            try {
                $extension = File::extension($imagePath);
                $fileName = $stockImage->id . '.' . $extension;
                $destinationPath = 'images/cache/' . $fileName;

                if ($skipExisting && Storage::disk('contabo')->exists($destinationPath)) {
                    $uploaded = true;
                } else {
                    // Upload to Contabo bucket, replacing if it exists
                    $uploaded = Storage::disk('contabo')->putFileAs(
                        'images/cache',
                        new \Illuminate\Http\File($imagePath),
                        $fileName
                    );
                }

                if ($uploaded) {
                    $this->info('Uploaded ' . $stockImage->id . ' to ' . $destinationPath);
                    $stockImage->image_uploaded = 1;
                    $uploadedCount++;

                    // Dispatch Kafka message to sync with mystore
                    dispatch(new PushDataServer([
                        'KAFKA_ACTION' => KafkaAction::UPLOAD_IMAGE,
                        'KAFKA_TOPICS' => KafkaTopics::STOCKS,
                        'action' => 'update',
                        'data' => [
                            'local_stock_id' => $stockImage->id,
                            'image_path' => $destinationPath,
                        ],
                    ]));
                } else {
                    $this->error('Failed to upload ' . $stockImage->id);
                    $stockImage->image_uploaded = 2;
                    $failedCount++;
                }
            } catch (\Exception $e) {
                $this->error('Error uploading ' . $stockImage->id . ': ' . $e->getMessage());
                $stockImage->image_uploaded = 2;
                $failedCount++;
            }

            $stockImage->saveQuietly();
        }

        $this->info("Completed batch: {$uploadedCount} uploaded, {$failedCount} failed.");

        return Command::SUCCESS;
    }
}
