<?php

namespace Tests\Feature;

use App\Jobs\ProcessInvoice;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ProcessInvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_saves_the_file_and_marks_the_invoice_as_processed(): void
    {
        Storage::fake('s3');
        $invoice = Invoice::factory()->create();

        ProcessInvoice::dispatchSync($invoice);

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_PROCESSED, $invoice->status);
        $this->assertSame("invoices/{$invoice->uuid}.json", $invoice->storage_path);
        $this->assertNotNull($invoice->processed_at);
        Storage::disk('s3')->assertExists($invoice->storage_path);
    }

    public function test_the_file_has_the_invoice_and_its_items(): void
    {
        Storage::fake('s3');
        $invoice = Invoice::factory()->create(['series' => 'F001', 'number' => 25]);
        $invoice->items()->create([
            'line_number' => 1,
            'description' => 'Producto demo',
            'quantity' => 1,
            'unit_price' => 100,
            'taxable_amount' => 100,
            'igv_amount' => 18,
            'total_amount' => 118,
        ]);

        ProcessInvoice::dispatchSync($invoice);

        $file = Storage::disk('s3')->json("invoices/{$invoice->uuid}.json");
        $this->assertSame('F001', $file['series']);
        $this->assertSame(25, $file['number']);
        $this->assertSame('118.00', $file['total_amount']);
        $this->assertSame('Producto demo', $file['items'][0]['description']);
    }

    public function test_it_ignores_a_repeated_message(): void
    {
        Storage::fake('s3');
        $invoice = Invoice::factory()->create([
            'status' => Invoice::STATUS_PROCESSED,
            'processed_at' => '2026-12-01 10:00:00',
        ]);

        ProcessInvoice::dispatchSync($invoice);

        $this->assertSame('2026-12-01 10:00:00', $invoice->refresh()->processed_at->toDateTimeString());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_it_fails_when_the_file_cannot_be_saved(): void
    {
        Storage::shouldReceive('disk->put')->andReturn(false);
        $invoice = Invoice::factory()->create();

        try {
            ProcessInvoice::dispatchSync($invoice);
            $this->fail('The job should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The invoice file could not be saved.', $exception->getMessage());
        }

        $this->assertNotSame(Invoice::STATUS_PROCESSED, $invoice->refresh()->status);
    }

    public function test_it_marks_the_invoice_as_failed_after_the_last_attempt(): void
    {
        $invoice = Invoice::factory()->create(['status' => Invoice::STATUS_PROCESSING]);

        (new ProcessInvoice($invoice))->failed(new RuntimeException('The invoice file could not be saved.'));

        $invoice->refresh();
        $this->assertSame(Invoice::STATUS_FAILED, $invoice->status);
        $this->assertSame('The invoice file could not be saved.', $invoice->processing_error);
    }

    public function test_a_late_failure_does_not_change_a_processed_invoice(): void
    {
        $invoice = Invoice::factory()->create();
        $job = new ProcessInvoice($invoice);
        Invoice::query()->update(['status' => Invoice::STATUS_PROCESSED]);

        $job->failed(new RuntimeException('Timeout'));

        $this->assertSame(Invoice::STATUS_PROCESSED, $invoice->refresh()->status);
    }
}
