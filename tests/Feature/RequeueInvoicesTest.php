<?php

namespace Tests\Feature;

use App\Jobs\ProcessInvoice;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RequeueInvoicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_sends_again_the_invoices_that_stayed_pending(): void
    {
        Queue::fake();
        $invoice = Invoice::factory()->create(['created_at' => now()->subMinutes(10)]);

        $this->artisan('invoices:requeue')->assertSuccessful();

        Queue::assertPushed(ProcessInvoice::class, 1);
        Queue::assertPushed(fn (ProcessInvoice $job) => $job->invoice->is($invoice));
    }

    public function test_it_leaves_recent_and_finished_invoices_alone(): void
    {
        Queue::fake();
        Invoice::factory()->create();
        Invoice::factory()->create([
            'status' => Invoice::STATUS_PROCESSED,
            'created_at' => now()->subMinutes(10),
        ]);

        $this->artisan('invoices:requeue')->assertSuccessful();

        Queue::assertNothingPushed();
    }
}
