<?php

declare(strict_types=1);

namespace Pushery\Billing\Invoicing;

use Override;
use Pushery\Billing\Contracts\GuardsInvoices;
use Pushery\Billing\Models\InvoiceRecord;

/**
 * The shipped default: it refuses no invoice, so an application that binds no guard of its own gets every document the
 * local engine raises.
 */
final readonly class AcceptsEveryInvoice implements GuardsInvoices
{
    #[Override]
    public function check(InvoiceRecord $invoice): void {}
}
