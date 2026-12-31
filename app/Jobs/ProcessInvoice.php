<?php

namespace App\Jobs;

use App\Models\Invoice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ProcessInvoice implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public int $backoff = 10;

    public function __construct(public readonly Invoice $invoice) {}

    public function handle(): void
    {
        // SQS can deliver the same message twice
        if ($this->invoice->status === Invoice::STATUS_PROCESSED) {
            return;
        }

        $this->invoice->update(['status' => Invoice::STATUS_PROCESSING]);

        $path = $this->saveFile();

        $this->invoice->update([
            'status' => Invoice::STATUS_PROCESSED,
            'storage_path' => $path,
            'processing_error' => null,
            'processed_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        Invoice::query()
            ->whereKey($this->invoice->id)
            ->where('status', '!=', Invoice::STATUS_PROCESSED)
            ->update([
                'status' => Invoice::STATUS_FAILED,
                'processing_error' => $exception?->getMessage(),
            ]);
    }

    private function saveFile(): string
    {
        $path = "invoices/{$this->invoice->uuid}.json";

        $document = Invoice::query()
            ->with('items')
            ->findOrFail($this->invoice->id)
            ->makeHidden(['id', 'status', 'storage_path', 'processing_error', 'processed_at']);

        $saved = Storage::disk('s3')->put($path, $document->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        if (! $saved) {
            throw new RuntimeException('The invoice file could not be saved.');
        }

        return $path;
    }
}
