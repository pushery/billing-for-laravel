<?php

declare(strict_types=1);

namespace Pushery\Billing\Invoicing;

use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Carbon;
use Pushery\Billing\Contracts\EInvoice;
use Pushery\Billing\Contracts\SellerPartyResolver;
use Pushery\Billing\Invoicing\Concerns\NormalizesInvoiceModel;
use Pushery\Billing\Marketplace\ConfigSellerPartyResolver;
use Pushery\Billing\Models\InvoiceRecord;
use Pushery\Billing\ValueObjects\EnInvoiceTaxTreatment;
use Pushery\Billing\ValueObjects\Money;

/**
 * A dependency-free EN 16931 writer in UN/CEFACT CII syntax — the XML ZUGFeRD/Factur-X embed in a
 * PDF/A-3. It is the CII twin of {@see XRechnungInvoice} (which emits the same EN 16931 model in UBL
 * syntax for standalone XRechnung); both share {@see NormalizesInvoiceModel} so the seller, buyer, lines
 * and tax bands are computed once and can never drift between the two syntaxes.
 *
 * CII is strictly sequence-ordered (unlike the looser UBL): every element must appear in the exact XSD
 * order, so the helpers below build each aggregate in that order. The EN 16931 guideline id marks the
 * profile; amounts are positive and a credit note carries type code 381 (not a negative total), exactly
 * as in the UBL writer.
 */
final readonly class ZugferdCiiInvoice implements EInvoice
{
    use NormalizesInvoiceModel;

    private const string RSM = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';

    private const string RAM = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';

    private const string UDT = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';

    /** The EN 16931 core guideline: the profile a conformant CII invoice claims (BT-24). */
    private const string GUIDELINE = 'urn:cen.eu:en16931:2017';

    private SellerPartyResolver $sellerResolver;

    public function __construct(
        Repository $config,
        ?SellerPartyResolver $sellerResolver = null,
    ) {
        // Optional and last, so `new ZugferdCiiInvoice($config)` still constructs. It defaults to the platform
        // company — the single-seller answer — so nothing about the rendered output changes without a binding.
        // Config is only needed to build that default resolver; the writer keeps no config of its own.
        $this->sellerResolver = $sellerResolver ?? new ConfigSellerPartyResolver($config);
    }

    public function render(InvoiceRecord $invoice): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        $root = $doc->createElementNS(self::RSM, 'rsm:CrossIndustryInvoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ram', self::RAM);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:udt', self::UDT);
        $doc->appendChild($root);

        $currency = $invoice->currency;
        $reference = $invoice->number ?? (string) $invoice->id;
        // How this document is taxed, derived once — the same call the UBL writer makes. Two readings of
        // one rule drift, and the drift shows up in whichever of the two formats nobody is looking at.
        $treatment = $this->taxTreatmentFor($invoice);

        $root->appendChild($this->documentContext($doc));
        $root->appendChild($this->document($doc, $reference, $this->typeCode($invoice), $invoice->issued_at ?? Carbon::now(), $this->documentNote($invoice)));

        $transaction = $doc->createElement('rsm:SupplyChainTradeTransaction');

        foreach ($treatment->lines as $index => $line) {
            $transaction->appendChild($this->line($doc, $index + 1, $line, $currency, $treatment));
        }

        $transaction->appendChild($this->headerAgreement($doc, $invoice, $reference, $treatment));
        $transaction->appendChild($this->headerDelivery($doc, $invoice));
        $transaction->appendChild($this->headerSettlement($doc, $currency, $treatment));

        $root->appendChild($transaction);

        return (string) $doc->saveXML();
    }

    private function documentContext(DOMDocument $doc): DOMElement
    {
        $context = $doc->createElement('rsm:ExchangedDocumentContext');
        $parameter = $doc->createElement('ram:GuidelineSpecifiedDocumentContextParameter');
        $this->el($doc, $parameter, 'ram:ID', self::GUIDELINE);
        $context->appendChild($parameter);

        return $context;
    }

    /**
     * `CarbonInterface` rather than `Carbon`, and that is a fix rather than a widening for its own sake.
     *
     * The parameter only ever gets formatted. Narrowing it to the mutable Carbon made this renderer reject a
     * document it had just been handed: a model straight out of `create()` returns the value it was given,
     * not the cast one, so an issuer that works in `CarbonImmutable` produced a document whose `issued_at`
     * was immutable — and rendering it raised a TypeError. Only a document read back from the database
     * worked, which is why every test here passed: they all build their rows and re-read them.
     *
     * The UBL writer never had the problem because it formats the value where it stands.
     */
    private function document(DOMDocument $doc, string $reference, string $typeCode, CarbonInterface $issuedAt, ?string $note = null): DOMElement
    {
        $document = $doc->createElement('rsm:ExchangedDocument');
        $this->el($doc, $document, 'ram:ID', $reference);
        // BT-3 type code: 380 invoice, 381 cancellation, 384 amendment, 389 self-billed invoice — derived
        // once in the shared trait. The code carries the correcting meaning, so amounts stay positive — a
        // negative total would be non-conformant.
        //
        // All four are named on purpose; the sibling writer carries the same sentence and the same reason.
        // Listing three reads as the complete table, and the one left out was 384 — the code that separates
        // an amendment from a cancellation for the authority reading the document.
        $this->el($doc, $document, 'ram:TypeCode', $typeCode);

        $issue = $doc->createElement('ram:IssueDateTime');
        // Qualifier 102 = CCYYMMDD, the only date format EN 16931 allows for the issue date (BT-2).
        $date = $this->el($doc, $issue, 'udt:DateTimeString', $issuedAt->format('Ymd'));
        $date->setAttribute('format', '102');
        $document->appendChild($issue);

        // BT-22: a self-billed document has to say it is one. Without the statement it reads as an ordinary
        // invoice issued by the wrong party, and the recipient cannot tell it was written under an
        // arrangement they agreed to. The application's note on a document stands in the same element. CII puts
        // the note after the issue date, and a document with neither has none.
        if ($note !== null) {
            $included = $doc->createElement('ram:IncludedNote');
            $this->el($doc, $included, 'ram:Content', $note);
            $document->appendChild($included);
        }

        return $document;
    }

    /** One line item (BG-25): product, net unit price, billed quantity, the line's VAT category and net. */
    private function line(DOMDocument $doc, int $number, Line $line, string $currency, EnInvoiceTaxTreatment $treatment): DOMElement
    {
        $item = $doc->createElement('ram:IncludedSupplyChainTradeLineItem');

        $lineDocument = $doc->createElement('ram:AssociatedDocumentLineDocument');
        $this->el($doc, $lineDocument, 'ram:LineID', (string) $number);
        $item->appendChild($lineDocument);

        $product = $doc->createElement('ram:SpecifiedTradeProduct');
        $this->el($doc, $product, 'ram:Name', $line->description);
        $item->appendChild($product);

        ['quantity' => $billed, 'price' => $unitPrice] = $this->quantityAndPrice($line, $currency);

        $agreement = $doc->createElement('ram:SpecifiedLineTradeAgreement');
        $price = $doc->createElement('ram:NetPriceProductTradePrice');
        $this->el($doc, $price, 'ram:ChargeAmount', $unitPrice);
        $agreement->appendChild($price);
        $item->appendChild($agreement);

        $delivery = $doc->createElement('ram:SpecifiedLineTradeDelivery');
        $quantity = $this->el($doc, $delivery, 'ram:BilledQuantity', $billed);
        $quantity->setAttribute('unitCode', $line->unit);
        $item->appendChild($delivery);

        $settlement = $doc->createElement('ram:SpecifiedLineTradeSettlement');
        $settlement->appendChild($this->lineTax($doc, $line->taxRate, $treatment));

        // BG-14 the period this line covers (BT-73 start, BT-74 end). Written only when the line states one,
        // so a document without periods is byte-for-byte what it always was. CII orders the billing period
        // after the line's tax and before its monetary summation.
        if ($line->hasPeriod()) {
            $period = $doc->createElement('ram:BillingSpecifiedPeriod');
            $this->periodDate($doc, $period, 'ram:StartDateTime', (string) $line->periodStart);
            $this->periodDate($doc, $period, 'ram:EndDateTime', (string) $line->periodEnd);
            $settlement->appendChild($period);
        }

        $summation = $doc->createElement('ram:SpecifiedTradeSettlementLineMonetarySummation');
        $this->amount($doc, $summation, 'ram:LineTotalAmount', $line->netMinor, $currency);
        $settlement->appendChild($summation);
        $item->appendChild($settlement);

        return $item;
    }

    /**
     * One end of a billing period, in the qualified form CII requires.
     *
     * Qualifier 102 = CCYYMMDD, the same one the issue date uses. A period stated in any other format is not
     * a date to a reader of this syntax, and the document would fail validation on a field that looks right.
     */
    private function periodDate(DOMDocument $doc, DOMElement $parent, string $name, string $date): void
    {
        $node = $doc->createElement($name);
        $value = $this->el($doc, $node, 'udt:DateTimeString', str_replace('-', '', $date));
        $value->setAttribute('format', '102');
        $parent->appendChild($node);
    }

    /**
     * The line-level VAT category (BT-151/152): code + rate only; the exemption reason lives on the header band. A line
     * outside the scope of VAT states no rate (BR-O-05).
     */
    private function lineTax(DOMDocument $doc, ?float $rate, EnInvoiceTaxTreatment $treatment): DOMElement
    {
        $tax = $doc->createElement('ram:ApplicableTradeTax');
        $category = EnInvoiceTaxCategory::forDocument($treatment->invoice, $rate);
        $this->el($doc, $tax, 'ram:TypeCode', 'VAT');
        $this->el($doc, $tax, 'ram:CategoryCode', $category->code);

        if (! $category->isOutsideScope()) {
            $this->el($doc, $tax, 'ram:RateApplicablePercent', $this->rate($treatment->reverseCharge || $treatment->exempt || $rate === null ? 0.0 : $rate));
        }

        return $tax;
    }

    private function headerAgreement(DOMDocument $doc, InvoiceRecord $invoice, string $reference, EnInvoiceTaxTreatment $treatment): DOMElement
    {
        $agreement = $doc->createElement('ram:ApplicableHeaderTradeAgreement');
        // BT-10 buyer reference: the Leitweg-ID for B2G, the invoice reference for B2B.
        $this->el($doc, $agreement, 'ram:BuyerReference', $this->buyerReference($invoice) ?? $reference);
        $seller = $this->seller($invoice);
        $agreement->appendChild($this->party($doc, 'ram:SellerTradeParty', $seller, $treatment->outsideScope, $seller->taxNumber));
        $agreement->appendChild($this->party($doc, 'ram:BuyerTradeParty', $this->buyer($invoice), $treatment->outsideScope));

        return $agreement;
    }

    /**
     * A seller/buyer trade party (BG-4/BG-7): identifier (BT-29/46), name, registration number (BT-30/47), postal
     * address, electronic address (BT-34/49), VAT id (BT-31/48), tax number (BT-32). A document outside the scope of VAT
     * states no VAT id of either party (BR-O-02); an electronic address derived from one stays, and so does the tax number.
     *
     * @param  ?string  $taxNumber  the tax number to state, which only the seller has
     */
    private function party(DOMDocument $doc, string $wrapper, Party $party, bool $outsideScope, ?string $taxNumber = null): DOMElement
    {
        $node = $doc->createElement($wrapper);

        if ($party->identifier !== null) {
            $this->el($doc, $node, 'ram:ID', $party->identifier);
        }

        $this->el($doc, $node, 'ram:Name', $party->name);

        if ($party->registrationNumber !== null) {
            $organization = $doc->createElement('ram:SpecifiedLegalOrganization');
            $this->el($doc, $organization, 'ram:ID', $party->registrationNumber);
            $node->appendChild($organization);
        }

        $address = $doc->createElement('ram:PostalTradeAddress');
        $this->el($doc, $address, 'ram:PostcodeCode', $party->postcode);
        $this->el($doc, $address, 'ram:LineOne', $party->address);
        $this->el($doc, $address, 'ram:CityName', $party->city);
        $this->el($doc, $address, 'ram:CountryID', $party->country);
        $node->appendChild($address);

        if ($party->endpointId !== null) {
            $communication = $doc->createElement('ram:URIUniversalCommunication');
            $uri = $this->el($doc, $communication, 'ram:URIID', $party->endpointId);
            $uri->setAttribute('schemeID', $party->endpointScheme);
            $node->appendChild($communication);
        }

        if ($party->vatId !== null && ! $outsideScope) {
            $node->appendChild($this->taxRegistration($doc, $party->vatId, 'VA'));
        }

        if ($taxNumber !== null) {
            $node->appendChild($this->taxRegistration($doc, $taxNumber, 'FC'));
        }

        return $node;
    }

    /** One number a party is registered for tax with: its VAT identifier (`VA`) or its tax number (`FC`). */
    private function taxRegistration(DOMDocument $doc, string $number, string $schemeId): DOMElement
    {
        $registration = $doc->createElement('ram:SpecifiedTaxRegistration');
        $this->el($doc, $registration, 'ram:ID', $number)->setAttribute('schemeID', $schemeId);

        return $registration;
    }

    /**
     * The trade settlement (BG-22): currency, one tax band per rate (BG-23), the totals, and — for a
     * credit note — the preceding-invoice reference (BG-3, BR-55).
     */
    private function headerSettlement(DOMDocument $doc, string $currency, EnInvoiceTaxTreatment $treatment): DOMElement
    {
        $settlement = $doc->createElement('ram:ApplicableHeaderTradeSettlement');
        $this->el($doc, $settlement, 'ram:InvoiceCurrencyCode', $currency);

        // The exemption reason (BT-120) travels on the treatment now, derived once for both syntaxes rather
        // than read again here — which is what guarantees the two renderings of one invoice cannot carry
        // different reason text.
        $invoice = $treatment->invoice;

        foreach ($treatment->bands as $band) {
            $settlement->appendChild($this->headerTax($doc, $band, $currency, $treatment));
        }

        // BG-14 the period the whole document covers. CII orders ram:BillingSpecifiedPeriod after the tax
        // bands and before the monetary summation, which is the same relative position the line-level period
        // takes inside its own settlement — the two are the same term at two levels, not two terms.
        if ($invoice->service_period_start !== null && $invoice->service_period_end !== null) {
            $period = $doc->createElement('ram:BillingSpecifiedPeriod');
            $this->periodDate($doc, $period, 'ram:StartDateTime', $invoice->service_period_start->format('Y-m-d'));
            $this->periodDate($doc, $period, 'ram:EndDateTime', $invoice->service_period_end->format('Y-m-d'));
            $settlement->appendChild($period);
        }

        // BT-9, for a document that still has an amount due (BR-CO-25). CII orders the payment terms after the
        // period and before the totals. A settled document states its amount as paid instead, and is due nothing.
        if (! $this->settled($invoice)) {
            $terms = $doc->createElement('ram:SpecifiedTradePaymentTerms');
            $this->periodDate($doc, $terms, 'ram:DueDateDateTime', $this->dueDateOf($invoice));
            $settlement->appendChild($terms);
        }

        $settlement->appendChild($this->monetarySummation(
            $doc,
            $treatment->net,
            $treatment->tax,
            $this->settled($invoice) ? $treatment->net + $treatment->tax : 0,
            $currency,
        ));

        // BG-3, as in the UBL half: the invoice a correction corrects, or the one an invoice charges again.
        $preceding = $invoice->isCorrection() ? $invoice->credited_invoice_number : $invoice->reinstatedInvoiceNumber();

        if ($preceding !== null) {
            $referenced = $doc->createElement('ram:InvoiceReferencedDocument');
            $this->el($doc, $referenced, 'ram:IssuerAssignedID', $preceding);
            $settlement->appendChild($referenced);
        }

        return $settlement;
    }

    /**
     * The delivery block (BT-72), which stays empty unless the document records when the supply happened.
     *
     * The element itself is always written: CII requires ApplicableHeaderTradeDelivery between the agreement
     * and the settlement whether or not it has content, and an empty one is exactly what this package has
     * emitted until now. So a document with no delivery date renders byte-for-byte as before.
     *
     * Never derived from the service period's end. A subscription billed in advance is issued on the first
     * of the month, and a derived value would assert a delivery in the future on a document dated before it
     * — in a machine-readable field, to a reader who has no way to tell it was inferred.
     */
    private function headerDelivery(DOMDocument $doc, InvoiceRecord $invoice): DOMElement
    {
        $delivery = $doc->createElement('ram:ApplicableHeaderTradeDelivery');

        if ($invoice->delivered_on !== null) {
            $event = $doc->createElement('ram:ActualDeliverySupplyChainEvent');
            $this->periodDate($doc, $event, 'ram:OccurrenceDateTime', $invoice->delivered_on->format('Y-m-d'));
            $delivery->appendChild($event);
        }

        return $delivery;
    }

    /**
     * A header-level tax band (BG-23). CII order: CalculatedAmount, TypeCode, [ExemptionReason],
     * BasisAmount, CategoryCode, [ExemptionReasonCode], RateApplicablePercent. A reverse charge is
     * category AE at 0% carrying the exemption reason BR-AE-* require — not the zero-rated Z a 0% rate
     * would otherwise get.
     *
     * @param  array{rate: ?float, taxable: int, tax: int}  $band
     */
    private function headerTax(DOMDocument $doc, array $band, string $currency, EnInvoiceTaxTreatment $treatment): DOMElement
    {
        $zeroRated = $treatment->reverseCharge || $treatment->exempt || $band['rate'] === null;

        $tax = $doc->createElement('ram:ApplicableTradeTax');
        $this->amount($doc, $tax, 'ram:CalculatedAmount', $zeroRated ? 0 : $band['tax'], $currency);
        $this->el($doc, $tax, 'ram:TypeCode', 'VAT');

        $category = EnInvoiceTaxCategory::forDocument($treatment->invoice, $band['rate']);

        if ($category->needsReason()) {
            // Derived from vat_note where the document carries one, and otherwise the wording that belongs to
            // the category — never hardcoded past that fallback. An amount collected on behalf of another party
            // keeps its own wording: the document's note is about the document's own supply.
            $this->el($doc, $tax, 'ram:ExemptionReason', $category->isCollectedOnBehalf() ? $category->reason : ($treatment->exemptionReason ?? $category->reason));
        }

        $this->amount($doc, $tax, 'ram:BasisAmount', $band['taxable'], $currency);
        $this->el($doc, $tax, 'ram:CategoryCode', $category->code);

        // AE, K and G each carry their own VATEX code, and so does a margin-taxed resale (E, VATEX-EU-F); any
        // other exempt supply (E) needs only its reason text (BR-E-10 accepts the text alone), so no code is
        // emitted for it.
        if ($category->vatexCode !== null) {
            $this->el($doc, $tax, 'ram:ExemptionReasonCode', $category->vatexCode);
        }

        // Only a supply outside the scope of VAT has no rate to state (BR-48).
        if (! $category->isOutsideScope()) {
            $this->el($doc, $tax, 'ram:RateApplicablePercent', $this->rate($zeroRated ? 0.0 : (float) $band['rate']));
        }

        return $tax;
    }

    /**
     * The document totals (BG-22). CII order: LineTotalAmount, TaxBasisTotalAmount, TaxTotalAmount,
     * GrandTotalAmount, TotalPrepaidAmount, DuePayableAmount. Only TaxTotalAmount carries the currencyID
     * attribute — a CII rule the other summation amounts must not repeat. What was already paid (BT-113) is
     * stated where there is any, and the amount due (BT-115) is what remains (BR-CO-16).
     */
    private function monetarySummation(DOMDocument $doc, int $net, int $tax, int $prepaid, string $currency): DOMElement
    {
        $summation = $doc->createElement('ram:SpecifiedTradeSettlementHeaderMonetarySummation');
        $this->amount($doc, $summation, 'ram:LineTotalAmount', $net, $currency);
        $this->amount($doc, $summation, 'ram:TaxBasisTotalAmount', $net, $currency);
        $taxTotal = $this->amount($doc, $summation, 'ram:TaxTotalAmount', $tax, $currency);
        $taxTotal->setAttribute('currencyID', $currency);
        $this->amount($doc, $summation, 'ram:GrandTotalAmount', $net + $tax, $currency);

        if ($prepaid !== 0) {
            $this->amount($doc, $summation, 'ram:TotalPrepaidAmount', $prepaid, $currency);
        }

        $this->amount($doc, $summation, 'ram:DuePayableAmount', $net + $tax - $prepaid, $currency);

        return $summation;
    }

    /** A decimal monetary amount element (no currencyID unless the caller adds it — a CII quirk). */
    private function amount(DOMDocument $doc, DOMElement $parent, string $name, int $minor, string $currency): DOMElement
    {
        return $this->el($doc, $parent, $name, Money::of($minor, $currency)->toDecimal());
    }

    /** Create a text element under a parent (text-node escaped, never string-concatenated), as XML 1.0 can carry it. */
    private function el(DOMDocument $doc, DOMElement $parent, string $name, string $text): DOMElement
    {
        $element = $doc->createElement($name);
        $element->appendChild($doc->createTextNode($this->xmlText($text)));
        $parent->appendChild($element);

        return $element;
    }

    private function sellerPartyResolver(): SellerPartyResolver
    {
        return $this->sellerResolver;
    }
}
