<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Illuminate\Contracts\Config\Repository;
use Pushery\Billing\Contracts\InvoiceNote;
use Pushery\Billing\Enums\DocumentSeries;
use Pushery\Billing\Enums\FanReceiptTier;
use Pushery\Billing\Enums\SettlementDocumentType;
use Pushery\Billing\Models\InvoiceRecord;

/**
 * The note on an invoice to a customer, read from `billing.invoices.note`.
 *
 * The value is a translation key or the text itself. A correction carries none, and neither does a document to a
 * seller: a settlement document, or the invoice for the commission the platform charges a seller. That invoice is
 * numbered in the commission series, as the platform's invoice to the buyer of an intermediated sale is, and the
 * buyer's carries a receipt tier while the seller's carries none.
 */
final readonly class ConfigInvoiceNote implements InvoiceNote
{
    public function __construct(private Repository $config) {}

    public function for(InvoiceRecord $invoice): ?string
    {
        if ($invoice->isCorrection() || $this->isToASeller($invoice)) {
            return null;
        }

        return ConfiguredText::from($this->config->get('billing.invoices.note'));
    }

    private function isToASeller(InvoiceRecord $invoice): bool
    {
        if ($invoice->settlement_document_type instanceof SettlementDocumentType) {
            return true;
        }

        return $invoice->document_series === DocumentSeries::CommissionInvoice
            && ! $invoice->receipt_tier instanceof FanReceiptTier;
    }
}
