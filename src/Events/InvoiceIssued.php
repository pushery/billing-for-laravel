<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Illuminate\Queue\SerializesModels;
use Pushery\Billing\Models\InvoiceRecord;

/**
 * The package issued a document of its own: an invoice, a receipt, a correction or a settlement to a seller.
 *
 * Raised once for every document written here, by whatever wrote it, a document an application writes through the
 * invoice model itself included. A document a provider issued is not one: the package mirrors it, and the provider's
 * event announces it ({@see InvoiceFinalized}). A later change of an issued document raises nothing.
 *
 * It reaches its listeners when the transaction the document was written in commits, the outermost one included, and a
 * run that rolls back raises nothing. An exception a listener throws is reported and changes nothing: the document
 * stands, and the run goes on.
 */
final readonly class InvoiceIssued implements BillingDomainEvent
{
    use SerializesModels;

    public function __construct(public InvoiceRecord $invoice) {}
}
