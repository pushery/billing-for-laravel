<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

use Pushery\Billing\Events\InvoiceNotIssued;
use Pushery\Billing\Models\InvoiceRecord;

/**
 * Refuses an invoice the local engine raises for an order, before it stands.
 *
 * An application that would rather issue no invoice than an incomplete one binds a guard of its own, one that refuses
 * an invoice without the customer's address, say. `OrderInvoiceIssuer` asks about each invoice it raises, with
 * everything on it: its number, the buyer, the lines, the tax, the language and the note. No other document is asked
 * about, and a correction cannot be refused, because it takes back what already counted.
 *
 * Throw to refuse. The message becomes the reason of {@see InvoiceNotIssued}, the failure goes to the application's
 * exception handler, no document stands and its number goes back to the series. Once the cause is fixed,
 * `OrderInvoiceIssuer::issue()` raises the invoice again.
 *
 * The row is already written when the application is asked, inside the transaction the issuing runs in. Keep the check
 * quick: a slow call to an outside service holds that transaction open, and with it the lock on the number series.
 */
interface GuardsInvoices
{
    public function check(InvoiceRecord $invoice): void;
}
