<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

use Pushery\Billing\Models\InvoiceRecord;

/**
 * The note an application puts on a document, such as the time a customer has to object to an invoice.
 *
 * The page, the PDF and both e-invoices (BT-22) state it. The shipped binding reads `billing.invoices.note`. Bind an
 * implementation of your own to word the note per document.
 *
 * ## When it is asked
 *
 * Once, as a document the package issues is written, in the language of that document, and the answer is frozen onto
 * it. At that moment the document is not stored yet and has no id, so an implementation decides by what the document
 * states. It is asked about every such document, corrections and settlement documents included, and decides for itself
 * which ones carry a note. An invoice mirrored from a provider is not asked about, and neither is a document whose
 * writer states a note.
 *
 * Null, or a text that is blank, means no note. An implementation that throws, or an answer that is not UTF-8 text, is
 * reported, and the document is written without a note.
 */
interface InvoiceNote
{
    public function for(InvoiceRecord $invoice): ?string;
}
