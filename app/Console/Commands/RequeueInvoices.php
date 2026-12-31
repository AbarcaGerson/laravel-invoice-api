<?php

namespace App\Console\Commands;

use App\Jobs\ProcessInvoice;
use App\Models\Invoice;
use Illuminate\Console\Command;

class RequeueInvoices extends Command
{
    private const MINUTES_PENDING = 5;

    protected $signature = 'invoices:requeue';

    protected $description = 'Send again to the queue the invoices that stayed pending';

    public function handle(): int
    {
        $invoices = Invoice::query()
            ->where('status', Invoice::STATUS_PENDING)
            ->where('created_at', '<=', now()->subMinutes(self::MINUTES_PENDING))
            ->lazyById();

        $sent = 0;

        foreach ($invoices as $invoice) {
            ProcessInvoice::dispatch($invoice);
            $sent++;
        }

        $this->info("Invoices sent to the queue: {$sent}");

        return self::SUCCESS;
    }
}
