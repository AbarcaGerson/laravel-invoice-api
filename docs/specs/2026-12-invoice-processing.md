# Invoice processing in the background

**Status:** building

## Problem

Creating a document file can be slow or fail. The client should not wait for it: the API saves the invoice, answers at once and a worker does the rest.

## Must do

- Creating an invoice sends one message to SQS and answers `201` with status `pending`.
- The worker marks the invoice `processing`, saves its file in S3 and marks it `processed`, with `storage_path` and `processed_at`.
- After 3 failed attempts the invoice is `failed`, with the reason in `processing_error`.
- `invoices:requeue` sends again the invoices that stayed `pending`.

## Must not touch

- How totals and IGV are calculated.
- The existing endpoints and the shape of their answers.

## Cases that can break

- SQS can deliver a message twice: a processed invoice is left as it is.
- The queue is down when the invoice is created: the invoice is saved, the error is logged and `invoices:requeue` sends it later.
- The worker dies halfway: the message returns to the queue after its visibility timeout, which is longer than the job timeout.

## Decisions

- The worker lives in this repository. It uses the same table and models as the API, so a second repository would only duplicate them.
- The file is a JSON copy of the invoice. A signed XML for SUNAT is a later step.
- Floci replaces AWS on the laptop, so nothing here costs money.

## How we know it is right

- `InvoiceTest`: the message is sent, and a queue that is down does not lose the invoice.
- `ProcessInvoiceTest`: processed, repeated and failed messages.
- `RequeueInvoicesTest`: only old pending invoices are sent again.
- By hand: the whole flow with Docker Compose and Floci.
