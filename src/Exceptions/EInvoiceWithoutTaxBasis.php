<?php

declare(strict_types=1);

namespace Pushery\Billing\Exceptions;

use RuntimeException;

/**
 * An e-invoice was asked of a document that states no basis for its tax: it has no line, or it does not say how much of
 * what was paid is tax.
 *
 * An e-invoice carries at least one line and one tax breakdown (BR-16, BR-CO-18). Writing an amount that was never
 * split would state what was paid as net, taxed at nothing, or a net of zero. Both are wrong figures on a document its
 * recipient books from, so no e-invoice is written. The printed page of the document still renders.
 *
 * Concatenation in this class assembles sentence text rather than behavior, so swapping or dropping
 * a fragment measures where the line was wrapped, not what a test asserts. The values themselves are
 * held by a dedicated guard that varies every parameter individually.
 *
 * @pest-mutate-ignore: ConcatSwitchSides,ConcatRemoveLeft,ConcatRemoveRight
 */
final class EInvoiceWithoutTaxBasis extends RuntimeException
{
    /** A document stored without a line. */
    public static function forDocumentWithoutLines(string $number): self
    {
        return new self(
            "Invoice {$number} cannot be written as an e-invoice: it has no line, and an e-invoice needs at least one "
            .'(BR-16). Write at least one line with its `net_minor` on the documents to come. An issued document keeps '
            .'what it was issued with, so correct this one with a document that has lines of its own.'
        );
    }

    /** A document whose tax was never determined. */
    public static function forDocument(string $number): self
    {
        return new self(
            "Invoice {$number} cannot be written as an e-invoice: its tax was never determined, so how much of what "
            .'was paid is tax is unknown. Determining it needs an `archetype` on the tier or add-on, the country of the '
            .'buyer and a period of at least one whole day. An issued document keeps what it was issued with, so remove '
            .'the cause for the sales to come and correct this one with a document of its own.'
        );
    }

    /** A document whose tax is established, but whose lines state no net amount. */
    public static function forLinesWithoutNet(string $number): self
    {
        return new self(
            "Invoice {$number} cannot be written as an e-invoice: its tax is established, but its lines state no net "
            .'amount. Every line needs `net_minor`. It is missing where the application wrote the lines without it, and '
            .'on a document the package issued before version 0.43.0. An issued document keeps its lines, so correct it '
            .'with a document of its own.'
        );
    }
}
