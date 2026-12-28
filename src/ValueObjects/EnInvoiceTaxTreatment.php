<?php

declare(strict_types=1);

namespace Pushery\Billing\ValueObjects;

use Pushery\Billing\Invoicing\Line;
use Pushery\Billing\Models\InvoiceRecord;

/**
 * How one document is taxed, derived once and carried whole through both EN 16931 writers.
 *
 * ## What this replaces
 *
 * Three primitives — `bool $reverseCharge`, `bool $exempt`, `?string $exemptionReason` — traveled through
 * eleven signatures in `src/Invoicing`, and ten of those took the `InvoiceRecord` they had just been derived
 * from as well. The object and its own derivation rode through the same parameter list.
 *
 * The sharpest of them was `XRechnungInvoice::taxCategory()`: three consecutive `bool` parameters, two with
 * defaults. Swapping two of those compiles, runs, and writes an EN 16931 category element with the wrong
 * category or without its reason text — the class of error a conformant validator rejects at the recipient,
 * not here.
 *
 * ## Why it carries the bands and the totals too
 *
 * Because that is the half that was actually duplicated. The derivation of `net`, `tax` and the band
 * breakdown stood byte-identically in both renderers' own `render()` — eight places in all. A value object
 * holding only the three tax characteristics would have left every one of them standing and added a class
 * beside them.
 *
 * The two renderers read this rule the same way today by coincidence, not by construction. Correct it in one
 * and the other keeps the old reading, and the resulting defect is format-specific: it shows up in whichever
 * of XRechnung or ZUGFeRD nobody happens to be looking at. That divergence is not hypothetical in this
 * package — the two Stripe purchase lanes drifted apart on exactly this shape.
 *
 * ## What it is not
 *
 * Not a renderer, and not a tax decision. Every value here is read off a document that was already issued and
 * frozen; nothing is computed about what the tax ought to be. `EnInvoiceTaxCategory::for()` remains the place
 * that decides a category, and its `bool $exempt` is a genuine decision input rather than state passed
 * through — which is why it keeps its own signature.
 */
final readonly class EnInvoiceTaxTreatment
{
    /**
     * @param  list<Line>  $lines  the document's lines, never empty from this package's writers, which refuse a document
     *                             without a line
     * @param  list<array{rate: ?float, taxable: int, tax: int}>  $bands  the per-rate breakdown BT-110 sums over; a band
     *                                                                    with no rate holds amounts collected on behalf of another party
     * @param  int  $net  the document net in minor units
     * @param  int  $tax  the document tax in minor units — always zero under a reverse charge
     * @param  ?string  $exemptionReason  BT-120, the reason text, or null where none is stated
     * @param  bool  $outsideScope  whether the document as a whole is outside the scope of VAT, which admits no
     *                              second category (BR-O-11): it then states no VAT identifier and no rate on a line,
     *                              and its breakdown states no rate in CII and 0 in XRechnung
     */
    public function __construct(
        public InvoiceRecord $invoice,
        public array $lines,
        public array $bands,
        public int $net,
        public int $tax,
        public bool $reverseCharge,
        public bool $exempt,
        public ?string $exemptionReason,
        public bool $outsideScope = false,
    ) {}

    /**
     * Whether this document carries no lines. Both writers of this package refuse such a document with
     * `EInvoiceWithoutTaxBasis`, so only a treatment somebody else built answers yes.
     */
    public function isLineless(): bool
    {
        return $this->lines === [];
    }
}
