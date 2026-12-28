<?php

declare(strict_types=1);

namespace Pushery\Billing\Invoicing;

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
 * A dependency-free EN 16931 / XRechnung invoice writer. It maps a stored invoice to a UBL 2.1 Invoice
 * document, and a cancellation to a UBL 2.1 CreditNote document, with the mandatory business terms —
 * customization id, business process, number, issue date, type code, currency, seller and buyer parties,
 * the per-rate tax breakdown, the document totals, and one line per item — using only PHP's built-in DOM.
 * The seller comes from the row's frozen `seller` snapshot, falling back to the resolver whose default is
 * the platform; the buyer, lines and tax split come from the immutable invoice row. ZUGFeRD (embedding this
 * XML in a PDF/A-3) is a separate writer that needs a PDF library; this plain-XML form is the B2G/B2B
 * baseline.
 */
final readonly class XRechnungInvoice implements EInvoice
{
    use NormalizesInvoiceModel;

    /**
     * The names that differ between the two UBL documents this writer produces; everything else is written alike.
     * The root also names the document's namespace.
     */
    private const array INVOICE = [
        'root' => 'Invoice',
        'typeCode' => 'cbc:InvoiceTypeCode',
        'line' => 'cac:InvoiceLine',
        'quantity' => 'cbc:InvoicedQuantity',
    ];

    private const array CREDIT_NOTE = [
        'root' => 'CreditNote',
        'typeCode' => 'cbc:CreditNoteTypeCode',
        'line' => 'cac:CreditNoteLine',
        'quantity' => 'cbc:CreditedQuantity',
    ];

    private const string CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private const string CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    /**
     * The specification identifier of XRechnung 3.0 (BT-24), as KoSIT's own rules define it. The `xoev-de` form named
     * the versions up to 2.3; a 3.0 document carrying it matched no XRechnung scenario of the validator.
     */
    private const string CUSTOMIZATION = 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0';

    /**
     * The business process (BT-23), which XRechnung's rules require of every document (PEPPOL-EN16931-R001): the
     * billing process of Peppol, the same for an Invoice and a CreditNote.
     */
    private const string PROFILE = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

    /** untdid 4461 code 58, a SEPA credit transfer: the payment means a configured account is paid by. */
    private const string SEPA_CREDIT_TRANSFER = '58';

    private SellerPartyResolver $sellerResolver;

    public function __construct(
        Repository $config,
        ?SellerPartyResolver $sellerResolver = null,
    ) {
        // Optional and last, so `new XRechnungInvoice($config)` still constructs. It defaults to the platform
        // company — the single-seller answer — so nothing about the rendered output changes without a binding.
        // Config is only needed to build that default resolver; the writer keeps no config of its own.
        $this->sellerResolver = $sellerResolver ?? new ConfigSellerPartyResolver($config);
    }

    public function render(InvoiceRecord $invoice): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        // BT-3 Type code: 380 invoice, 381 cancellation, 384 amendment, 389 self-billed invoice — derived
        // once in the shared concern so UBL and CII never disagree. It also decides which document is written:
        // UBL takes 381 in a CreditNote alone, and the other three in an Invoice alone (BR-CL-01).
        $typeCode = $this->typeCode($invoice);
        $creditNote = $typeCode === '381';
        $names = $creditNote ? self::CREDIT_NOTE : self::INVOICE;

        $root = $doc->createElementNS("urn:oasis:names:specification:ubl:schema:xsd:{$names['root']}-2", $names['root']);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', self::CAC);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', self::CBC);
        $doc->appendChild($root);

        $currency = $invoice->currency;

        $reference = $invoice->number ?? (string) $invoice->id;

        $correction = $invoice->isCorrection();

        $this->el($doc, $root, 'cbc:CustomizationID', self::CUSTOMIZATION);
        $this->el($doc, $root, 'cbc:ProfileID', self::PROFILE);
        $this->el($doc, $root, 'cbc:ID', $reference);
        $this->el($doc, $root, 'cbc:IssueDate', ($invoice->issued_at ?? Carbon::now())->format('Y-m-d'));

        // BT-9, for a document that still has an amount due (BR-CO-25). A settled document states its amount as
        // paid instead, below, and is due nothing. An Invoice states the day right after its issue date. A
        // CreditNote has no element for it there and states it with the payment means, so a seller without an
        // account leaves it nowhere to stand.
        $dueDate = $this->settled($invoice) ? null : $this->dueDateOf($invoice);

        if ($dueDate !== null && ! $creditNote) {
            $this->el($doc, $root, 'cbc:DueDate', $dueDate);
        }

        // The code, not a negative amount, carries the correcting meaning, so the amounts below stay positive. A
        // cancellation and an amendment are two different documents that a tax authority tells apart by it.
        $this->el($doc, $root, $names['typeCode'], $typeCode);

        // BT-22: a self-billed document has to say it is one. Without the statement it reads as an ordinary
        // invoice issued by the wrong party, and the recipient cannot tell it was written under an
        // arrangement they agreed to. The application's note on a document stands in the same element. The UBL
        // schema places a document-level note after the type code and before the currency, and a document with
        // neither has none.
        $note = $this->documentNote($invoice);

        if ($note !== null) {
            $this->el($doc, $root, 'cbc:Note', $note);
        }

        $this->el($doc, $root, 'cbc:DocumentCurrencyCode', $currency);
        // BT-10 Buyer reference (the Leitweg-ID for B2G); defaults to the invoice reference for B2B.
        $this->el($doc, $root, 'cbc:BuyerReference', $this->buyerReference($invoice) ?? $reference);

        // BG-14 the period the whole document covers (BT-73 start, BT-74 end). Distinct from the periods on
        // the lines below: a reader asks which months the document is for before reading a line, and
        // answering that by reducing a set of line periods means every reader has to agree on how. UBL
        // orders cac:InvoicePeriod after cbc:BuyerReference and before the references, so it goes here.
        // Absent entirely on a document that states no period, which keeps every existing one byte-identical.
        if ($invoice->service_period_start !== null && $invoice->service_period_end !== null) {
            $period = $doc->createElement('cac:InvoicePeriod');
            $this->el($doc, $period, 'cbc:StartDate', $invoice->service_period_start->format('Y-m-d'));
            $this->el($doc, $period, 'cbc:EndDate', $invoice->service_period_end->format('Y-m-d'));
            $root->appendChild($period);
        }

        // BG-3 Preceding invoice reference: a correction must name the invoice it corrects (BR-55), and an invoice
        // that charges a credited amount again names the invoice it charges again. UBL orders cac:BillingReference
        // after cbc:BuyerReference and before the parties.
        $preceding = $correction ? $invoice->credited_invoice_number : $invoice->reinstatedInvoiceNumber();

        if ($preceding !== null) {
            $root->appendChild($this->billingReference($doc, $preceding));
        }

        // How this document is taxed, derived once. An intra-EU B2B reverse charge makes every band and line
        // VAT category AE at 0% with an exemption reason on the document band — not the zero-rated Z a 0%
        // rate would otherwise get, which a conformant EN 16931 validator rejects here.
        //
        // The same call the CII writer makes. Two readings of one rule drift, and the drift is
        // format-specific: it appears in whichever of the two nobody is looking at.
        $treatment = $this->taxTreatmentFor($invoice);

        $seller = $this->seller($invoice);

        $root->appendChild($this->party($doc, 'cac:AccountingSupplierParty', $seller, $treatment->outsideScope, $seller->taxNumber));
        $root->appendChild($this->party($doc, 'cac:AccountingCustomerParty', $this->buyer($invoice), $treatment->outsideScope));

        // BT-72 the date the supply was actually made. Written only from the recorded date, never derived
        // from the period's end: a subscription billed in advance issues on the first of the month, and a
        // derived value would state a delivery in the future on a document dated before it. UBL orders
        // cac:Delivery after the parties and before the payment and tax blocks.
        if ($invoice->delivered_on !== null) {
            $delivery = $doc->createElement('cac:Delivery');
            $this->el($doc, $delivery, 'cbc:ActualDeliveryDate', $invoice->delivered_on->format('Y-m-d'));
            $root->appendChild($delivery);
        }

        // BG-16 Payment instructions, which XRechnung makes mandatory (BR-DE-1). The account the seller is paid on comes
        // with the seller, so a document keeps the instructions it was issued with. UBL orders cac:PaymentMeans after
        // cac:Delivery and before the tax total. A seller with no account configured gets none, and its document is
        // short of BR-DE-1 rather than carrying an instruction nobody gave.
        if ($seller->iban !== null) {
            $root->appendChild($this->paymentMeans($doc, $seller, $creditNote ? $dueDate : null));
        }

        $root->appendChild($this->taxTotal($doc, $currency, $treatment));
        $root->appendChild($this->monetaryTotal(
            $doc,
            $treatment->net,
            $treatment->tax,
            $this->settled($invoice) ? $treatment->net + $treatment->tax : 0,
            $currency,
        ));

        foreach ($treatment->lines as $index => $line) {
            $root->appendChild($this->line($doc, $index + 1, $line, $currency, $treatment, $names));
        }

        return (string) $doc->saveXML();
    }

    /** Create a text element under a parent (text-node escaped, never string-concatenated), as XML 1.0 can carry it. */
    private function el(DOMDocument $doc, DOMElement $parent, string $name, string $text): DOMElement
    {
        $element = $doc->createElement($name);
        $element->appendChild($doc->createTextNode($this->xmlText($text)));
        $parent->appendChild($element);

        return $element;
    }

    /** A preceding-invoice reference (BG-3/BT-25): the number of the invoice a credit note credits. */
    private function billingReference(DOMDocument $doc, string $creditedNumber): DOMElement
    {
        $node = $doc->createElement('cac:BillingReference');
        $documentReference = $doc->createElement('cac:InvoiceDocumentReference');
        $this->el($doc, $documentReference, 'cbc:ID', $creditedNumber);
        $node->appendChild($documentReference);

        return $node;
    }

    /**
     * A supplier/customer party wrapper with identifier (BT-29/46), postal address, optional VAT and tax schemes, legal
     * name and registration number (BT-30/47). A document outside the scope of VAT states no VAT id of either party
     * (BR-O-02); an electronic address derived from one stays, and so does the tax number.
     *
     * @param  ?string  $taxNumber  the tax number to state (BT-32), which only the seller has
     */
    private function party(DOMDocument $doc, string $wrapper, Party $party, bool $outsideScope, ?string $taxNumber = null): DOMElement
    {
        $node = $doc->createElement($wrapper);
        $partyNode = $doc->createElement('cac:Party');
        $node->appendChild($partyNode);

        if ($party->endpointId !== null) {
            $endpoint = $this->el($doc, $partyNode, 'cbc:EndpointID', $party->endpointId);
            $endpoint->setAttribute('schemeID', $party->endpointScheme);
        }

        if ($party->identifier !== null) {
            $identification = $doc->createElement('cac:PartyIdentification');
            $this->el($doc, $identification, 'cbc:ID', $party->identifier);
            $partyNode->appendChild($identification);
        }

        $address = $doc->createElement('cac:PostalAddress');
        $this->el($doc, $address, 'cbc:StreetName', $party->address);
        $this->el($doc, $address, 'cbc:CityName', $party->city);
        $this->el($doc, $address, 'cbc:PostalZone', $party->postcode);
        $country = $doc->createElement('cac:Country');
        $this->el($doc, $country, 'cbc:IdentificationCode', $party->country);
        $address->appendChild($country);
        $partyNode->appendChild($address);

        if ($party->vatId !== null && ! $outsideScope) {
            $partyNode->appendChild($this->partyTaxScheme($doc, $party->vatId, 'VAT'));
        }

        if ($taxNumber !== null) {
            $partyNode->appendChild($this->partyTaxScheme($doc, $taxNumber, 'FC'));
        }

        $legal = $doc->createElement('cac:PartyLegalEntity');
        $this->el($doc, $legal, 'cbc:RegistrationName', $party->name);

        if ($party->registrationNumber !== null) {
            $this->el($doc, $legal, 'cbc:CompanyID', $party->registrationNumber);
        }

        $partyNode->appendChild($legal);

        // BG-6 Seller contact, which XRechnung makes mandatory with all three terms (BR-DE-2, BR-DE-5 to 7); the same
        // group is the buyer's BG-9. UBL orders cac:Contact after cac:PartyLegalEntity, and its terms Name, Telephone,
        // ElectronicMail.
        if ($party->hasContact()) {
            $contact = $doc->createElement('cac:Contact');

            foreach (['cbc:Name' => $party->contactName, 'cbc:Telephone' => $party->contactPhone, 'cbc:ElectronicMail' => $party->contactEmail] as $term => $value) {
                if ($value !== null) {
                    $this->el($doc, $contact, $term, $value);
                }
            }

            $partyNode->appendChild($contact);
        }

        return $node;
    }

    /** One number a party is registered for tax with: its VAT identifier (`VAT`) or its tax number (`FC`). */
    private function partyTaxScheme(DOMDocument $doc, string $number, string $schemeId): DOMElement
    {
        $taxScheme = $doc->createElement('cac:PartyTaxScheme');
        $this->el($doc, $taxScheme, 'cbc:CompanyID', $number);
        $scheme = $doc->createElement('cac:TaxScheme');
        $this->el($doc, $scheme, 'cbc:ID', $schemeId);
        $taxScheme->appendChild($scheme);

        return $taxScheme;
    }

    /**
     * BG-16 with BG-17: a SEPA credit transfer to the seller's account (BT-81 code 58, BT-84 the IBAN, BT-85 the
     * account name, BT-86 the BIC). XRechnung requires the account for code 58 (BR-DE-23-a) and no card or mandate
     * beside it (BR-DE-23-b).
     *
     * @param  ?string  $dueDate  the day the amount is due (BT-9), where the payment means state it (a CreditNote)
     */
    private function paymentMeans(DOMDocument $doc, Party $seller, ?string $dueDate): DOMElement
    {
        $node = $doc->createElement('cac:PaymentMeans');
        $this->el($doc, $node, 'cbc:PaymentMeansCode', self::SEPA_CREDIT_TRANSFER);

        if ($dueDate !== null) {
            $this->el($doc, $node, 'cbc:PaymentDueDate', $dueDate);
        }

        $account = $doc->createElement('cac:PayeeFinancialAccount');
        $this->el($doc, $account, 'cbc:ID', (string) $seller->iban);
        $this->el($doc, $account, 'cbc:Name', $seller->name);

        if ($seller->bic !== null) {
            $branch = $doc->createElement('cac:FinancialInstitutionBranch');
            $this->el($doc, $branch, 'cbc:ID', $seller->bic);
            $account->appendChild($branch);
        }

        $node->appendChild($account);

        return $node;
    }

    /**
     * The tax total plus a subtotal per distinct rate (BG-23). The document-level TaxAmount is the
     * caller-supplied sum of the band taxes, so BT-110 always equals the sum of the BT-117s (BR-CO-14).
     */
    private function taxTotal(DOMDocument $doc, string $currency, EnInvoiceTaxTreatment $treatment): DOMElement
    {
        $node = $doc->createElement('cac:TaxTotal');
        $this->money($doc, $node, 'cbc:TaxAmount', $treatment->tax, $currency);

        foreach ($treatment->bands as $band) {
            $subtotal = $doc->createElement('cac:TaxSubtotal');
            $this->money($doc, $subtotal, 'cbc:TaxableAmount', $band['taxable'], $currency);
            // A reverse-charge (AE) or exempt (E) band carries zero tax — the buyer accounts for it, or there
            // is none (BR-AE-* / BR-E-*).
            $this->money($doc, $subtotal, 'cbc:TaxAmount', $treatment->reverseCharge || $treatment->exempt ? 0 : $band['tax'], $currency);
            // The document-level band carries the exemption reason (BT-120/121) for a reverse charge or exemption.
            $subtotal->appendChild($this->taxCategory($doc, 'cac:TaxCategory', $band['rate'], $treatment, onBreakdown: true));

            $node->appendChild($subtotal);
        }

        return $node;
    }

    /**
     * The document totals (BG-22). What was already paid (BT-113) is stated where there is any, between the
     * total and the amount due, and the amount due (BT-115) is what remains (BR-CO-16).
     */
    private function monetaryTotal(DOMDocument $doc, int $net, int $tax, int $prepaid, string $currency): DOMElement
    {
        $node = $doc->createElement('cac:LegalMonetaryTotal');
        $this->money($doc, $node, 'cbc:LineExtensionAmount', $net, $currency);
        $this->money($doc, $node, 'cbc:TaxExclusiveAmount', $net, $currency);
        $this->money($doc, $node, 'cbc:TaxInclusiveAmount', $net + $tax, $currency);

        if ($prepaid !== 0) {
            $this->money($doc, $node, 'cbc:PrepaidAmount', $prepaid, $currency);
        }

        $this->money($doc, $node, 'cbc:PayableAmount', $net + $tax - $prepaid, $currency);

        return $node;
    }

    /**
     * A VAT category element (TaxCategory / ClassifiedTaxCategory). Normally the category code follows the
     * rate: a positive rate is Standard-rated ("S"); a zero rate is Zero-rated ("Z") — emitting "S" with a
     * 0% rate violates EN 16931 BR-S-05/06. A reverse charge overrides both: category "AE" at 0%, and — on
     * the document-level band ($onBreakdown) — the exemption reason (BT-121 code + BT-120 text) that BR-AE-*
     * require. The line-level ClassifiedTaxCategory carries the code + rate only; the reason lives once, on
     * the band. Outside the scope of VAT (O) a line states no rate (BR-O-05) and the band states 0: EN 16931
     * lets a band leave it out (BR-48), and XRechnung asks every band for one (BR-DE-14). UBL order inside
     * cac:TaxCategory: ID, Percent, TaxExemptionReasonCode/Reason, TaxScheme.
     */
    private function taxCategory(DOMDocument $doc, string $name, ?float $rate, EnInvoiceTaxTreatment $treatment, bool $onBreakdown = false): DOMElement
    {
        $category = $doc->createElement($name);

        // Decided by the shared authority rather than here. A copy of this rule in each writer would be two
        // places it can drift — with no symptom, because each document stays internally consistent and only
        // a reader comparing a UBL and a CII rendering of the same invoice would ever see them disagree.
        $resolved = EnInvoiceTaxCategory::forDocument($treatment->invoice, $rate);

        $this->el($doc, $category, 'cbc:ID', $resolved->code);

        // A line outside the scope of VAT states no rate. Its band does, and it is 0: such a document charges no tax.
        if ($onBreakdown || ! $resolved->isOutsideScope()) {
            $this->el($doc, $category, 'cbc:Percent', $this->rate($treatment->reverseCharge || $treatment->exempt || $rate === null ? 0.0 : $rate));
        }

        if ($onBreakdown && $resolved->needsReason()) {
            // AE, K and G each carry their own VATEX code, and so does a margin-taxed resale (E, VATEX-EU-F); any
            // other exempt supply (E) needs only its reason text (BR-E-10 accepts the text alone). BT-120 is the derived reason (from vat_note), falling back to
            // the wording that belongs to the category — never hardcoded past that fallback. An amount collected on
            // behalf of another party keeps its own wording: the document's note is about the document's own supply.
            if ($resolved->vatexCode !== null) {
                $this->el($doc, $category, 'cbc:TaxExemptionReasonCode', $resolved->vatexCode);
            }

            $this->el($doc, $category, 'cbc:TaxExemptionReason', $resolved->isCollectedOnBehalf() ? $resolved->reason : ($treatment->exemptionReason ?? $resolved->reason));
        }

        $scheme = $doc->createElement('cac:TaxScheme');
        $this->el($doc, $scheme, 'cbc:ID', 'VAT');
        $category->appendChild($scheme);

        return $category;
    }

    /** @param  array{root: string, typeCode: string, line: string, quantity: string}  $names */
    private function line(DOMDocument $doc, int $number, Line $line, string $currency, EnInvoiceTaxTreatment $treatment, array $names): DOMElement
    {
        $node = $doc->createElement($names['line']);
        $this->el($doc, $node, 'cbc:ID', (string) $number);

        ['quantity' => $billed, 'price' => $unitPrice] = $this->quantityAndPrice($line, $currency);

        $quantity = $this->el($doc, $node, $names['quantity'], $billed);
        $quantity->setAttribute('unitCode', $line->unit);

        $this->money($doc, $node, 'cbc:LineExtensionAmount', $line->netMinor, $currency);

        // BG-14 the period this line covers (BT-73 start, BT-74 end). Written only when the line states one,
        // so a document without periods is byte-for-byte what it always was. UBL orders cac:InvoicePeriod
        // after the line amount and before the item.
        if ($line->hasPeriod()) {
            $period = $doc->createElement('cac:InvoicePeriod');
            $this->el($doc, $period, 'cbc:StartDate', (string) $line->periodStart);
            $this->el($doc, $period, 'cbc:EndDate', (string) $line->periodEnd);
            $node->appendChild($period);
        }

        $item = $doc->createElement('cac:Item');
        $this->el($doc, $item, 'cbc:Name', $line->description);
        $item->appendChild($this->taxCategory($doc, 'cac:ClassifiedTaxCategory', $line->taxRate, $treatment));
        $node->appendChild($item);

        $price = $doc->createElement('cac:Price');
        $this->el($doc, $price, 'cbc:PriceAmount', $unitPrice)->setAttribute('currencyID', $currency);
        $node->appendChild($price);

        return $node;
    }

    /** A monetary element with the currency attribute and a decimal amount. */
    private function money(DOMDocument $doc, DOMElement $parent, string $name, int $minor, string $currency): void
    {
        $element = $this->el($doc, $parent, $name, Money::of($minor, $currency)->toDecimal());
        $element->setAttribute('currencyID', $currency);
    }

    private function sellerPartyResolver(): SellerPartyResolver
    {
        return $this->sellerResolver;
    }
}
