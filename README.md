# Laravel Invoice API

[![Tests](https://github.com/AbarcaGerson/laravel-invoice-api/actions/workflows/tests.yml/badge.svg)](https://github.com/AbarcaGerson/laravel-invoice-api/actions/workflows/tests.yml)

API that creates invoices, answers at once and processes them in the background with AWS SQS and S3.

## How It Works

1. The API receives an invoice, calculates its totals and saves it in MySQL as `pending`.
2. It sends a message to SQS and answers `201` without waiting.
3. A worker takes the message, saves a JSON copy of the invoice in S3 and marks it `processed`.
4. After 3 failed attempts the invoice is `failed`, with the reason in `processing_error`.

```mermaid
flowchart LR
    Client -->|POST /api/invoices| API
    API -->|pending| MySQL
    API -->|message| SQS
    SQS --> Worker
    Worker -->|JSON file| S3
    Worker -->|processed or failed| MySQL
```

See the [spec](docs/specs/2026-12-invoice-processing.md) for the cases that can break and the decisions taken.

## Local Services

| Service | Container | Host Port | Internal Host |
| --- | --- | --- | --- |
| Laravel API | `invoice_api` | `8002` | `api:8000` |
| Worker | `invoice_api_worker` | | |
| MySQL | `invoice_api_mysql` | `3309` | `db:3306` |
| Floci (local AWS) | `invoice_api_floci` | `4568` | `floci:4566` |

Floci replaces SQS and S3 on the laptop, so no AWS account is needed.

## First Setup

```bash
cp .env.example .env
docker compose up --build -d
docker compose exec api php artisan key:generate
docker compose exec api php artisan migrate
docker compose exec api php artisan aws:create-resources
docker compose restart worker
```

Then open:

```text
http://localhost:8002
```

Run the tests:

```bash
docker compose exec api php artisan test
```

The worker keeps the code in memory: after changing a job, run `docker compose restart worker`.

## API Endpoints

Health check:

```http
GET /api/health
```

List invoices:

```http
GET /api/invoices
```

Create invoice:

```http
POST /api/invoices
Content-Type: application/json
```

Request body:

```json
{
  "document_type": "01",
  "operation_type": "0101",
  "series": "F001",
  "number": 1,
  "issue_date": "2026-07-29",
  "due_date": "2026-08-05",
  "customer_document_type": "6",
  "customer_document_number": "20123456789",
  "customer_name": "Cliente Demo SAC",
  "customer_email": "cliente@example.com",
  "currency": "PEN",
  "items": [
    {
      "product_code": "SERV-001",
      "description": "Servicio de consulta veterinaria",
      "unit_code": "NIU",
      "quantity": 2,
      "unit_price": 100,
      "tax_affectation_type": "10"
    },
    {
      "product_code": "PROD-001",
      "description": "Producto demo",
      "unit_code": "NIU",
      "quantity": 1,
      "unit_price": 50,
      "tax_affectation_type": "10"
    }
  ]
}
```

The API calculates invoice totals from the item lines. Clients do not send `taxable_amount`, `igv_amount` or `total_amount`.

The number cannot be repeated for the same document type and series: the API answers `422`.

IGV depends on the `tax_affectation_type` of each item:

| Code | Meaning | IGV |
| --- | --- | --- |
| `10` | Taxed (default) | 18% |
| `20` | Exempt | 0 |
| `30` | Not subject to IGV | 0 |
| `40` | Export | 0 |

Other codes are rejected because their tax is not calculated yet.

Show invoice:

```http
GET /api/invoices/{id}
```

## Invoice Header Fields

| Field | Purpose |
| --- | --- |
| `document_type` | Electronic document type. `01` invoice, `03` receipt, `07` credit note, `08` debit note |
| `operation_type` | SUNAT/Greenter operation type. Default `0101` |
| `series` / `number` | Document numbering |
| `issue_date` / `due_date` | Document dates |
| `customer_document_type` | Customer document type. Example: `6` for RUC |
| `customer_document_number` | Customer document number |
| `taxable_amount` | Calculated taxable base. Only items with IGV |
| `igv_amount` | Calculated IGV amount |
| `total_amount` | Calculated document total |

## Invoice Statuses

| Status | Meaning |
| --- | --- |
| `pending` | Invoice was created and is waiting for async processing |
| `processing` | Worker is processing the invoice |
| `processed` | Worker finished and stored the generated file |
| `failed` | Worker failed to process the invoice |

## When Something Fails

| Case | What happens |
| --- | --- |
| SQS delivers a message twice | A processed invoice is left as it is |
| The queue is down | The invoice is saved as `pending`. Send it again with `php artisan invoices:requeue` |
| The worker stops halfway | The message returns to the queue after 60 seconds |
| S3 keeps failing | After 3 attempts the invoice is `failed`. Try again with `php artisan queue:retry all` |

## Current Status

- Invoices are created, sent to SQS, processed by the worker and stored in S3.
- Automated tests run on every push with GitHub Actions.
- Next: a signed XML for SUNAT instead of the JSON copy.
