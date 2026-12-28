<?php

declare(strict_types=1);

namespace Pushery\Billing\Invoicing;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Traits\Localizable;
use Pushery\Billing\Contracts\PdfRenderer;
use Pushery\Billing\Contracts\SellerPartyResolver;
use Pushery\Billing\Enums\TaxationBasis;
use Pushery\Billing\Models\InvoiceRecord;
use Pushery\Billing\Support\LocalizedDate;
use Pushery\Billing\Support\LocalizedMoney;
use Pushery\Billing\Support\LocalizedNumber;
use Pushery\Billing\Support\RecordsFile;
use Pushery\Billing\ValueObjects\Money;

/**
 * Renders one of the package's own invoices to a human-readable document — the local counterpart to a
 * provider's hosted invoice PDF, for a driver that supplies none.
 *
 * It has two stages, and the split is the point: html() produces a complete, deterministic HTML document
 * from the invoice row and a publishable Blade template, with no browser and no PDF toolchain involved — so
 * it is fast and snapshot-testable. pdf() hands that HTML to the PdfRenderer seam, which a consumer binds to
 * an actual toolchain. Nothing here reaches a provider; the document is built entirely from the local row.
 */
final readonly class InvoiceDocumentRenderer
{
    use Localizable;

    public function __construct(
        private ViewFactory $views,
        private PdfRenderer $pdf,
        private MarginDocumentGuard $margins,
        private SellerPartyResolver $sellers,
    ) {}

    /** The prescribed wording for this document's goods class, or nothing where the jurisdiction supplies none. */
    private function marginNote(TaxationBasis $basis): ?string
    {
        $key = $this->margins->wordingKey($basis);

        return $key === null ? null : (string) Lang::get($key);
    }

    /**
     * The invoice as a complete HTML document — deterministic, browser-free, and testable as a snapshot.
     *
     * Rendered in the language the document was written in, whoever opens it and in whatever language they use the
     * rest of the application. A document from before that language was kept renders in the current one.
     */
    public function html(InvoiceRecord $invoice): string
    {
        $render = fn (): string => $this->views->make('billing::invoice', $this->data($invoice))->render();

        if ($invoice->locale === null) {
            return $render();
        }

        return $this->withLocale($invoice->locale, $render);
    }

    /** The invoice as PDF bytes, via the bound PdfRenderer. Throws PdfRendererUnavailable if none is bound. */
    public function pdf(InvoiceRecord $invoice): string
    {
        return $this->pdf->render($this->html($invoice));
    }

    /** Whether a PDF toolchain is bound at all, so a screen can offer a download before anybody asks for one. */
    public function rendersPdf(): bool
    {
        return ! $this->pdf instanceof UnavailablePdfRenderer;
    }

    /**
     * The view data. Money is formatted here (not in the template) so the template stays presentation-only
     * and the amounts are computed once. A line's own net is used; the document net/tax/total come from the
     * stored figures, which are authoritative.
     *
     * @return array<string, mixed>
     */
    private function data(InvoiceRecord $invoice): array
    {
        $currency = $invoice->currency;
        // The language the document is written in, which html() has made the current one. Its labels and its
        // `lang` attribute come from the same locale, so every amount and rate on it is written in that language too.
        $locale = Lang::getLocale();
        $lines = $this->lines($invoice, $currency, $locale);

        // When the supply took place, from the columns the XML writers read: BT-73 and BT-74, both ends or neither,
        // and BT-72. A period of one day is stated as that day, and once where it is the delivery day as well.
        $from = $invoice->service_period_start?->format('Y-m-d');
        $to = $invoice->service_period_end?->format('Y-m-d');
        $period = $this->period($from, $to);
        $delivered = $this->day($invoice->delivered_on?->format('Y-m-d'));
        $supplyDays = array_values(array_unique(array_filter([$period['day'], $delivered])));

        // An amount collected on behalf of another party is part of what was paid and none of the issuer's supply, so
        // the rate and the tax are stated over the rest, and the amount stands apart between them and the total.
        $collected = $this->collectedMinor($invoice);
        $subtotal = $invoice->subtotal_minor ?? ($invoice->total_minor - ($invoice->tax_minor ?? 0) - $collected);
        $tax = $invoice->tax_minor ?? 0;

        // A short receipt states the gross with its rate in one sum and names nobody. Splitting it into net
        // and tax, or printing an empty recipient block, would make a document that is deliberately
        // anonymous look like an incomplete invoice — and a reader would go looking for the missing name.
        $itemized = $invoice->receipt_tier?->itemisesTax() ?? true;

        // A margin-taxed document states no tax and no rate — stating either is treated as a separate
        // statement of tax, which the seller then owes on top of what they already owe on the margin. The
        // prescribed wording is what makes the document legible as margin-taxed; without it the same page
        // reads as an ordinary sale that forgot its tax, and a buyer may ask for a figure that must never
        // be given.
        $margin = $invoice->taxation_basis?->taxesMarginOnly() ?? false;

        if ($margin) {
            $this->margins->assertNoStatedTax($invoice);
            $itemized = false;
        }

        $marginNote = null;

        if ($margin && $invoice->taxation_basis instanceof TaxationBasis) {
            $marginNote = $this->marginNote($invoice->taxation_basis);
        }

        return [
            'marginScheme' => $margin,
            'marginNote' => $marginNote,
            'seller' => $this->seller($invoice)->toArray(),
            'buyer' => $itemized && is_array($invoice->buyer) ? $invoice->buyer : [],
            'itemisesTax' => $itemized,
            // No rate at all on a margin document: naming the rate is itself a statement of tax.
            'taxRate' => $margin ? null : $this->rateLabel($invoice, $locale),
            'number' => $invoice->number ?? (string) $invoice->id,
            'issuedAt' => $invoice->issued_at ?? $invoice->created_at,
            'isCorrection' => $invoice->isCorrection(),
            // The two statements the machine-readable half has always carried and this one did not. Read
            // from the same source the XML writers read, so the halves of one document cannot drift apart
            // again -- which they did, silently, because only one half is checked by a validator.
            'selfBilled' => $invoice->isSelfBilled(),
            'correctsNumber' => $invoice->credited_invoice_number,
            'reinstatesNumber' => $invoice->reinstatedInvoiceNumber(),
            'servicePeriod' => $period['range'],
            'supplyDays' => $supplyDays,
            'reverseCharge' => (bool) $invoice->reverse_charge,
            'vatNote' => $this->vatNote($invoice),
            'note' => $invoice->note,
            'lines' => $lines,
            'subtotal' => LocalizedMoney::format(Money::of($subtotal, $currency), $locale),
            // A dash where nobody determined the tax; under a reverse charge it is settled, at nothing.
            'tax' => $invoice->tax_minor === null && ! $invoice->reverse_charge ? '—' : LocalizedMoney::format(Money::of($tax, $currency), $locale),
            'total' => LocalizedMoney::format(Money::of($invoice->total_minor, $currency), $locale),
            'collected' => $collected === 0 ? null : LocalizedMoney::format(Money::of($collected, $currency), $locale),
            'supplyTotal' => LocalizedMoney::format(Money::of($invoice->total_minor - $collected, $currency), $locale),
        ];
    }

    /**
     * What the document's lines collected on behalf of another party, in minor units, where the document states it apart.
     *
     * Apart exactly where the e-invoice of the same document states it in a band of its own. On a document that is
     * exempt, margin-taxed or outside the scope as a whole the amount belongs to the document's one band, and the page
     * says no more than the machine-readable half does.
     */
    private function collectedMinor(InvoiceRecord $invoice): int
    {
        $raw = $invoice->getAttribute('lines');
        $collected = 0;

        foreach (is_array($raw) ? $raw : [] as $line) {
            $parsed = is_array($line) ? Line::fromArray($line) : null;

            if ($parsed?->collectedOnBehalf() === true) {
                $collected += $parsed->netMinor;
            }
        }

        if ($collected === 0 || ! EnInvoiceTaxCategory::forDocument($invoice, null)->isCollectedOnBehalf()) {
            return 0;
        }

        return $collected;
    }

    /**
     * The note below the totals: the one stored on the document, or what the sale of a multi-purpose voucher says about
     * its tax, from the key BT-120 reads. Read in the language of the document, which html() has made the current one.
     */
    private function vatNote(InvoiceRecord $invoice): ?string
    {
        $stored = is_string($invoice->vat_note) ? $invoice->vat_note : null;

        return ($stored ?? '') === '' && EnInvoiceTaxCategory::isMultiPurposeVoucherSale($invoice)
            ? (string) Lang::get('billing::invoice.multi_purpose_voucher_note')
            : $stored;
    }

    /** The single rate a short receipt states beside its gross, or null where the document itemizes. */
    private function rateLabel(InvoiceRecord $invoice, string $locale): ?string
    {
        $bps = $invoice->tax_rate_bps;

        return $bps === null ? null : LocalizedNumber::percent($bps / 100, $locale);
    }

    /**
     * A period as the document writes it: a range, the one day where it starts and ends on the same one, or nothing
     * where it lacks an end.
     *
     * @return array{range: array{from: string, to: string}|null, day: string|null}
     */
    private function period(?string $from, ?string $to): array
    {
        $first = $this->day($from);
        $last = $this->day($to);

        if ($first === null || $last === null) {
            return ['range' => null, 'day' => null];
        }

        if ($first === $last) {
            return ['range' => null, 'day' => $first];
        }

        return ['range' => ['from' => $first, 'to' => $last], 'day' => null];
    }

    /**
     * A day written out in the language of the document, or null where the stored text is no date. It stays the day that
     * is stored: nothing converts it into another time zone.
     */
    private function day(?string $day): ?string
    {
        // A line holds whatever the application stored, so only a date written as one is read, a time after it left out.
        $date = $day !== null && preg_match('/^\d{4}-\d{2}-\d{2}(?=$|[T ])/', $day) === 1 ? RecordsFile::day(substr($day, 0, 10)) : null;

        return $date instanceof CarbonImmutable ? LocalizedDate::long($date) : null;
    }

    /**
     * @return list<array{description: string, quantity: string, unitPrice: string, net: string, rate: string, period: array{from: string, to: string}|null, day: string|null}>
     */
    private function lines(InvoiceRecord $invoice, string $currency, string $locale): array
    {
        $raw = $invoice->getAttribute('lines');
        $out = [];
        $from = $invoice->service_period_start?->format('Y-m-d');
        $to = $invoice->service_period_end?->format('Y-m-d');
        // Without both ends the document states no period, so every period of a line differs from it.
        $documentPeriod = $from === null || $to === null ? [null, null] : [$from, $to];
        // A voucher sale is outside the scope of VAT, and no line of it states a rate.
        $voucher = EnInvoiceTaxCategory::isMultiPurposeVoucherSale($invoice);
        // Where the document states its tax, what was paid for a line without a net is a gross amount, and it would not
        // add up with the net total below the lines.
        $taxStated = $invoice->tax_minor !== null;

        foreach (is_array($raw) ? $raw : [] as $line) {
            if (! is_array($line)) {
                continue;
            }

            $parsed = Line::fromArray($line);
            // A line states its period only where it is another one than the head of the document already names.
            $own = [$parsed->periodStart, $parsed->periodEnd] !== $documentPeriod;
            $period = $this->period($own ? $parsed->periodStart : null, $own ? $parsed->periodEnd : null);
            $out[] = [
                'description' => $parsed->description,
                'quantity' => $parsed->quantity,
                'unitPrice' => LocalizedMoney::format(Money::of($parsed->unitPriceMinor, $currency), $locale),
                'net' => $parsed->netUnstated && $taxStated ? '—' : LocalizedMoney::format(Money::of($parsed->netMinor, $currency), $locale),
                // A dash where no rate is stated: an amount collected on behalf of another party is not taxed at 0 %,
                // and neither is a line whose net was never stated, or one of a voucher sale.
                'rate' => $voucher || $parsed->netUnstated || $parsed->taxRate === null ? '—' : LocalizedNumber::percent($parsed->taxRate, $locale),
                'period' => $period['range'],
                'day' => $period['day'],
            ];
        }

        return $out;
    }

    /**
     * The seller named on this document, resolved the way the XML writers resolve it.
     *
     * Not `config('billing.company')` outright, because the two halves of a hybrid ZUGFeRD document would then
     * disagree: `ZugferdPdfInvoice` embeds `ZugferdCiiInvoice`'s XML -- which reads the frozen per-document
     * `seller` snapshot -- into the PDF this class renders, which would name the platform whatever the row
     * said. On a self-billed settlement the visible page would name the platform while the machine-readable
     * half named the creator, in one file, about the one fact the document exists to state.
     *
     * A hybrid format exists so that a person and a machine read the same invoice. Two answers to "who
     * supplied this" is not an imprecision; which one counts depends on which software opens the file.
     *
     * For a document whose snapshot names no seller ({@see InvoiceRecord::namesASeller()}) the resolver's default is
     * the platform company, so a single-seller invoice names the company configured in `billing.company`.
     */
    private function seller(InvoiceRecord $invoice): Party
    {
        $snapshot = $invoice->getAttribute('seller');

        if (is_array($snapshot) && $invoice->namesASeller($snapshot)) {
            return Party::fromArray($snapshot);
        }

        return $this->sellers->sellerFor($invoice);
    }
}
