<?php

namespace Database\Factories;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => fake()->uuid(),
            'document_type' => '01',
            'operation_type' => '0101',
            'series' => 'F001',
            'number' => fake()->unique()->numberBetween(1, 99999),
            'issue_date' => '2026-07-29',
            'customer_document_type' => '6',
            'customer_document_number' => '20123456789',
            'customer_name' => 'Cliente Demo SAC',
            'currency' => 'PEN',
            'taxable_amount' => 100,
            'igv_amount' => 18,
            'total_amount' => 118,
            'status' => Invoice::STATUS_PENDING,
        ];
    }
}
