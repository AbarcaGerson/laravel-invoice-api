<?php

namespace Tests\Feature;

use App\Jobs\ProcessInvoice;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class InvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_it_creates_an_invoice_with_its_items(): void
    {
        $response = $this->postJson('/api/invoices', $this->invoiceData());

        $response->assertCreated();
        $response->assertJsonPath('data.series', 'F001');
        $response->assertJsonPath('data.number', 1);
        $response->assertJsonCount(2, 'data.items');

        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_items', 2);
    }

    public function test_a_new_invoice_is_pending(): void
    {
        $response = $this->postJson('/api/invoices', $this->invoiceData());

        $response->assertJsonPath('data.status', Invoice::STATUS_PENDING);
    }

    public function test_it_sends_the_invoice_to_the_queue(): void
    {
        $this->postJson('/api/invoices', $this->invoiceData());

        $invoice = Invoice::query()->firstOrFail();
        Queue::assertPushed(ProcessInvoice::class, 1);
        Queue::assertPushed(fn (ProcessInvoice $job) => $job->invoice->is($invoice));
    }

    public function test_a_rejected_invoice_is_not_sent_to_the_queue(): void
    {
        $this->postJson('/api/invoices', [])->assertUnprocessable();

        Queue::assertNothingPushed();
    }

    public function test_it_saves_the_invoice_when_the_queue_is_down(): void
    {
        Queue::shouldReceive('connection->push')->andThrow(new RuntimeException('Queue is down'));

        $response = $this->postJson('/api/invoices', $this->invoiceData());

        $response->assertCreated();
        $response->assertJsonPath('data.status', Invoice::STATUS_PENDING);
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_it_calculates_igv_and_totals_from_the_items(): void
    {
        $response = $this->postJson('/api/invoices', $this->invoiceData());

        // 2 x 100.00 + 1 x 50.00 = 250.00, and 18% of 250.00 is 45.00
        $response->assertJsonPath('data.taxable_amount', '250.00');
        $response->assertJsonPath('data.igv_amount', '45.00');
        $response->assertJsonPath('data.total_amount', '295.00');
    }

    public function test_it_rounds_each_item_to_two_decimals(): void
    {
        $data = $this->invoiceData();
        $data['items'] = [
            ['description' => 'Producto demo', 'quantity' => 3, 'unit_price' => 33.33],
        ];

        $response = $this->postJson('/api/invoices', $data);

        // 18% of 99.99 is 17.9982
        $response->assertJsonPath('data.items.0.taxable_amount', '99.99');
        $response->assertJsonPath('data.items.0.igv_amount', '18.00');
        $response->assertJsonPath('data.items.0.total_amount', '117.99');
    }

    public function test_it_ignores_totals_sent_by_the_client(): void
    {
        $data = $this->invoiceData();
        $data['total_amount'] = 1;

        $response = $this->postJson('/api/invoices', $data);

        $response->assertCreated();
        $response->assertJsonPath('data.total_amount', '295.00');
    }

    public function test_it_uses_default_values_for_optional_fields(): void
    {
        $data = $this->invoiceData();
        unset($data['currency'], $data['operation_type'], $data['items'][0]['unit_code']);

        $response = $this->postJson('/api/invoices', $data);

        $response->assertCreated();
        $response->assertJsonPath('data.currency', 'PEN');
        $response->assertJsonPath('data.operation_type', '0101');
        $response->assertJsonPath('data.items.0.unit_code', 'NIU');
    }

    public function test_it_saves_the_series_in_uppercase(): void
    {
        $data = $this->invoiceData();
        $data['series'] = 'f001';

        $response = $this->postJson('/api/invoices', $data);

        $response->assertJsonPath('data.series', 'F001');
    }

    public function test_it_requires_the_main_fields(): void
    {
        $response = $this->postJson('/api/invoices', []);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors([
            'document_type',
            'series',
            'number',
            'issue_date',
            'customer_document_type',
            'customer_document_number',
            'customer_name',
            'items',
        ]);
    }

    public function test_it_rejects_an_invoice_without_items(): void
    {
        $data = $this->invoiceData();
        $data['items'] = [];

        $response = $this->postJson('/api/invoices', $data);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('items');
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_it_rejects_an_unknown_document_type(): void
    {
        $data = $this->invoiceData();
        $data['document_type'] = '99';

        $response = $this->postJson('/api/invoices', $data);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('document_type');
    }

    public function test_it_rejects_a_due_date_before_the_issue_date(): void
    {
        $data = $this->invoiceData();
        $data['due_date'] = '2026-07-28';

        $response = $this->postJson('/api/invoices', $data);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('due_date');
    }

    public function test_it_rejects_an_item_with_zero_quantity(): void
    {
        $data = $this->invoiceData();
        $data['items'][0]['quantity'] = 0;

        $response = $this->postJson('/api/invoices', $data);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('items.0.quantity');
    }

    public function test_it_rejects_a_repeated_invoice_number(): void
    {
        $this->postJson('/api/invoices', $this->invoiceData())->assertCreated();

        $response = $this->postJson('/api/invoices', $this->invoiceData());

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('number');
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_items', 2);
    }

    public function test_it_allows_the_same_number_in_another_series(): void
    {
        $this->postJson('/api/invoices', $this->invoiceData())->assertCreated();

        $data = $this->invoiceData();
        $data['series'] = 'F002';

        $this->postJson('/api/invoices', $data)->assertCreated();
    }

    public function test_it_does_not_charge_igv_on_exempt_items(): void
    {
        // 20 exempt, 30 not subject to IGV, 40 export
        foreach (['20', '30', '40'] as $index => $taxAffectationType) {
            $data = $this->invoiceData();
            $data['number'] = $index + 1;
            $data['items'] = [
                [
                    'description' => 'Producto demo',
                    'quantity' => 1,
                    'unit_price' => 100,
                    'tax_affectation_type' => $taxAffectationType,
                ],
            ];

            $response = $this->postJson('/api/invoices', $data);

            $response->assertCreated();
            $response->assertJsonPath('data.igv_amount', '0.00');
            $response->assertJsonPath('data.total_amount', '100.00');
        }
    }

    public function test_it_charges_igv_only_on_the_taxed_items(): void
    {
        $data = $this->invoiceData();
        $data['items'][1]['tax_affectation_type'] = '20';

        $response = $this->postJson('/api/invoices', $data);

        // 200.00 taxed + 36.00 of IGV + 50.00 exempt
        $response->assertJsonPath('data.taxable_amount', '200.00');
        $response->assertJsonPath('data.igv_amount', '36.00');
        $response->assertJsonPath('data.total_amount', '286.00');
    }

    public function test_it_rejects_a_tax_affectation_type_it_cannot_calculate(): void
    {
        $data = $this->invoiceData();
        $data['items'][0]['tax_affectation_type'] = '11';

        $response = $this->postJson('/api/invoices', $data);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors('items.0.tax_affectation_type');
    }

    public function test_it_shows_an_invoice_with_its_items(): void
    {
        $this->postJson('/api/invoices', $this->invoiceData());
        $invoice = Invoice::query()->firstOrFail();

        $response = $this->getJson("/api/invoices/{$invoice->id}");

        $response->assertOk();
        $response->assertJsonPath('data.uuid', $invoice->uuid);
        $response->assertJsonCount(2, 'data.items');
    }

    public function test_it_returns_404_when_the_invoice_does_not_exist(): void
    {
        $response = $this->getJson('/api/invoices/999');

        $response->assertNotFound();
    }

    public function test_it_lists_15_invoices_per_page_with_the_newest_first(): void
    {
        for ($number = 1; $number <= 16; $number++) {
            $data = $this->invoiceData();
            $data['number'] = $number;

            $this->postJson('/api/invoices', $data)->assertCreated();
            $this->travel(1)->minutes();
        }

        $response = $this->getJson('/api/invoices');

        $response->assertOk();
        $response->assertJsonPath('total', 16);
        $response->assertJsonCount(15, 'data');
        $response->assertJsonPath('data.0.number', 16);
    }

    private function invoiceData(): array
    {
        return [
            'document_type' => '01',
            'operation_type' => '0101',
            'series' => 'F001',
            'number' => 1,
            'issue_date' => '2026-07-29',
            'due_date' => '2026-08-05',
            'customer_document_type' => '6',
            'customer_document_number' => '20123456789',
            'customer_name' => 'Cliente Demo SAC',
            'customer_email' => 'cliente@example.com',
            'currency' => 'PEN',
            'items' => [
                [
                    'product_code' => 'SERV-001',
                    'description' => 'Servicio demo',
                    'unit_code' => 'NIU',
                    'quantity' => 2,
                    'unit_price' => 100,
                    'tax_affectation_type' => '10',
                ],
                [
                    'product_code' => 'PROD-001',
                    'description' => 'Producto demo',
                    'unit_code' => 'NIU',
                    'quantity' => 1,
                    'unit_price' => 50,
                    'tax_affectation_type' => '10',
                ],
            ],
        ];
    }
}
