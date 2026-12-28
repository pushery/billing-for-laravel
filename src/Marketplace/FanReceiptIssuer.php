<?php

declare(strict_types=1);

namespace Pushery\Billing\Marketplace;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Pushery\Billing\Contracts\MerchantPartyResolver;
use Pushery\Billing\Enums\DocumentSeries;
use Pushery\Billing\Enums\FanReceiptTier;
use Pushery\Billing\Enums\InvoiceStatus;
use Pushery\Billing\Enums\SupplyRegime;
use Pushery\Billing\Enums\TaxExemptionReason;
use Pushery\Billing\Invoicing\Party;
use Pushery\Billing\Models\InvoiceRecord;
use Pushery\Billing\Support\DocumentLineTexts;
use Pushery\Billing\Support\LineDescriptions;
use Pushery\Billing\Tax\UnionMembership;
use Pushery\Billing\ValueObjects\DeemedSupplyOfGoodsTax;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\ProviderComputedTax;
use Pushery\Billing\ValueObjects\ServicePeriod;
use Pushery\Billing\ValueObjects\SupplyTaxCharacteristics;

/**
 * The buyer's document for a routed sale, at the least tier the purchase needs.
 *
 * The tier decision is made elsewhere ({@see FanReceiptTierResolver}); this issues what it decided. What it
 * adds is the consequence that decision has for data: the two lower tiers carry no buyer identity at all,
 * because they do not need one — and a document that carried it anyway would be collection without a ground.
 *
 * In a commission chain that matters twice over. The buyer's identity is not merely surplus there: the same
 * document that names them also names the platform as seller, and pairing the two is how a buyer and a
 * merchant learn each other's identity from a receipt neither asked for.
 *
 * A buyer who asks for a full invoice is the one case where the data is collected, because then it is
 * required — and the asking is what makes it lawful to hold. A caller who supplies buyer details for a lower
 * tier is refused rather than quietly trimmed: passing them means the call site believes they belong on the
 * document, and silently dropping them would leave that belief in place and untested.
 *
 * Nothing here is jurisdictional. Which purchase falls into which tier, and at what threshold, is the
 * resolver's answer — {@see FanReceiptTierResolver}, which reads the threshold from the plain config key
 * `billing.marketplace.receipts.small_amount_threshold_minor` and consults no profile. This turns a tier
 * into a row.
 */
final readonly class FanReceiptIssuer
{
    /**
     * The frozen characteristics a restatement does not carry over, and why each one differs.
     *
     * Stated rather than achieved by omission. A restatement assembled from a hand-written list of columns
     * beside the one `issue()` writes drifts from it, and a column nobody typed is not an error: the row is
     * valid, the totals add up, and the document no longer says when the supply happened or why it was exempt.
     *
     * So the carried set is derived from {@see InvoiceRecord::FROZEN_SCALARS} — the same list the
     * immutability guard reads — and this is the exception list. A column that changes on a restatement is a
     * decision somebody made, and it belongs here with its reason.
     *
     * @var list<string>
     */
    public const array RESTATED_DIFFERENTLY = [
        // A new document gets a new number, from the series of the document it restates.
        'number',
        // Its own date of issue: a restatement is issued on the day it is asked for, in the year its number is drawn
        // for. The day of the sale stays on it as the date of supply, below.
        'issued_at',
        // The date of supply, which a restatement keeps as the receipt recorded it. A receipt that recorded none was
        // issued on the day of the sale, and that day becomes the restatement's date of supply, unless the receipt
        // covers a period, which states its own.
        'delivered_on',
        // That is the whole point of the restatement: the short receipt becomes a full invoice.
        'receipt_tier',
        // Set explicitly to the series of the document it restates.
        'document_series',
        // A unique index spans period and series, so a second row carrying the same period could not exist.
        'settlement_period',
        // The claim on the settled charge belongs to the first document over that sale. A restatement that
        // claimed it again would hand the sale's exclusive slot to a second row, undoing from inside the
        // application the constraint the database holds.
        'charge_claim_key',
    ];

    public function __construct(
        private DocumentNumberAllocator $numbers,
        private Repository $config,
        private MerchantPartyResolver $merchantParty,
    ) {}

    /**
     * Issue the buyer's document for a routed sale.
     *
     * @param  Money  $gross  what the buyer paid
     * @param  ?array<string, mixed>  $buyer  the buyer's details — permitted only for a full invoice
     * @param  ?ServicePeriod  $period  the stretch this document covers, where it covers one. A subscription
     *                                  cycle is a part supply and its document says which part; a one-off
     *                                  purchase has no period and states none.
     * @param  ?SupplyTaxCharacteristics  $characteristics  what the supply was, in the terms its tax treatment turns on
     * @param  ?string  $provider  which provider the charge reference belongs to — the money, not the supply
     * @param  int|ProviderComputedTax  $taxRateBps  a rate in basis points, or the whole position a provider
     *                                               computed. A union rather than an eleventh parameter: the
     *                                               position already carries its rate, so the two are one
     *                                               argument's worth of meaning — what this document's tax
     *                                               position is. Given a position, the base and the tax are
     *                                               written as they arrived rather than derived, because on a
     *                                               provider-taxed sale every figure the document states has
     *                                               to be one the provider stated.
     *
     * The tax characteristics are frozen here for the same reason the rate and the tier already are: the
     * document has to keep saying what the supply was, after the product behind it has legitimately
     * changed. They arrive from the caller rather than being looked up, because nothing in this class is
     * jurisdictional and the catalog is the consuming application's.
     *
     * They travel as one argument. Each characteristic is known on its own, which is why every field of
     * `SupplyTaxCharacteristics` is nullable, and an empty set is exactly as valid as a full one. As separate
     * parameters of a long signature they would be filled positionally, and a characteristic inserted in the
     * middle would shift every argument after it past type-compatible pairs, silently, since the statics
     * cannot tell one `?CarbonImmutable` from another. A single argument cannot be mis-ordered.
     *
     * Everything defaults to null, so a call site that passes no characteristics writes a row without them:
     * the columns are nullable.
     */
    public function issue(
        Model $buyerOwner,
        FanReceiptTier $tier,
        Money $gross,
        int|ProviderComputedTax $taxRateBps,
        CarbonImmutable $soldOn,
        ?string $chargeReference = null,
        ?array $buyer = null,
        ?ServicePeriod $period = null,
        ?SupplyTaxCharacteristics $characteristics = null,
        ?string $provider = null,
    ): InvoiceRecord {
        return $this->write(
            buyerOwner: $buyerOwner,
            tier: $tier,
            gross: $gross,
            taxRateBps: $taxRateBps,
            soldOn: $soldOn,
            chargeReference: $chargeReference,
            buyer: $buyer,
            period: $period,
            characteristics: $characteristics,
            provider: $provider,
            lineDescription: null,
        );
    }

    /**
     * The document issue() describes, with its line naming what was bought where the caller knows it.
     *
     * Private, so the public signature keeps its ten parameters: only a sale whose goods the platform supplies
     * itself names them on the line, and it comes through issueDeemedSupplyOfGoods().
     *
     * @param  ?array<string, mixed>  $buyer  the buyer's details, permitted only for a full invoice
     * @param  ?string  $lineDescription  what the line names; a purchase or a subscription period where it is null
     */
    private function write(
        Model $buyerOwner,
        FanReceiptTier $tier,
        Money $gross,
        int|ProviderComputedTax $taxRateBps,
        CarbonImmutable $soldOn,
        ?string $chargeReference,
        ?array $buyer,
        ?ServicePeriod $period,
        ?SupplyTaxCharacteristics $characteristics,
        ?string $provider,
        ?string $lineDescription,
    ): InvoiceRecord {
        // A caller that knows none of them says so with an empty set rather than by omission. Every field
        // is nullable, so there is no partially-filled case to rule on: the columns stay null exactly where
        // the caller had nothing, which is what they already did when these were eight separate arguments.
        $characteristics ??= SupplyTaxCharacteristics::unknown();

        $this->refuseBuyerBelowFullInvoice($buyer, $tier);

        if ($taxRateBps instanceof ProviderComputedTax && ! $taxRateBps->accountsFor($gross)) {
            throw new InvalidArgumentException(
                'The base and the tax a provider computed do not add up to what the buyer paid, so they are '
                .'not the split of this sale. A document written from them would disagree with the payment '
                .'its reader holds it against — which is the one defect they exist to prevent.'
            );
        }

        $rateBps = $taxRateBps instanceof ProviderComputedTax ? $taxRateBps->rateBps : $taxRateBps;

        // Tax as the difference from the gross, the same way the sale was priced: computing the net from the
        // rate and the tax from the net loses a cent the buyer nonetheless paid.
        //
        // Where the provider computed it, the split is taken rather than made. The rate is still stated —
        // a tax document has to name one — but it is the provider's own, and deriving the amounts from it
        // again would replace two exact figures with two of this package's, which may differ by the cent
        // that rounding falls on. The rate then no longer reproduces the amounts beside it, and on a tax
        // document that is not a rounding difference but a contradiction a reader can check against the
        // payment.
        [$net, $tax] = $taxRateBps instanceof ProviderComputedTax
            ? [$taxRateBps->net, $taxRateBps->tax]
            : $gross->baseFromMarkup($taxRateBps);

        $locale = LineDescriptions::languageFor($buyerOwner);

        // Everything below is inside the closure for one reason: `issueOnce()` may not run it at all. A cycle
        // that already has a document returns that document, and a number drawn on the way to finding that
        // out would be a number no document carries.
        return $this->issueOnce($buyerOwner, $period, fn (): InvoiceRecord => InvoiceRecord::model()::query()->create([
            'owner_type' => $buyerOwner->getMorphClass(),
            'owner_id' => $buyerOwner->getKey(),
            'number' => $this->numbers->allocate(DocumentSeries::BuyerReceipt, $soldOn->year),
            'currency' => $gross->currency,
            'status' => InvoiceStatus::Open,
            'issued_at' => $soldOn,
            // The language of the line below, stated so that the two cannot differ.
            'locale' => $locale,
            'subtotal_minor' => $net->minorUnits,
            'tax_minor' => $tax->minorUnits,
            'total_minor' => $gross->minorUnits,
            'tax_rate_bps' => $rateBps,
            'fan_gross_minor' => $gross->minorUnits,
            'supply_regime' => SupplyRegime::CommissionChain,
            // The regime's locked twin, written out rather than left implied — and the reason is a guard,
            // not tidiness. Three checks on the model read this column and all three return early without
            // it, so none of them has ever fired on a document this package issued.
            //
            // Two of the three become tautological once it is derived here (the posture comes from the
            // regime, so it cannot contradict it), and that is the trade. The third does not: it compares
            // the posture against the party actually snapshotted as seller, and catches a document that
            // claims the platform is deemed supplier while naming somebody else. That one is worth two
            // tautologies — and it stays sharp for rows a consumer writes, which this model is public
            // surface for.
            'seller_posture' => SupplyRegime::CommissionChain->requiredPosture(),
            'document_series' => DocumentSeries::BuyerReceipt,
            // The tier this document is, frozen when it is issued. It was decided from this document's own
            // gross, and re-deriving it later — after a threshold moved, say — would render the document as
            // something it never was.
            'receipt_tier' => $tier,
            // The tax characteristics of the supply, frozen beside the tier and for the same reason. The
            // renderers and the periodic return read these columns and had no writer at all: every document
            // this package issued carried null, and both readers treat null as an answer rather than as an
            // absence — the EN 16931 category reads it as "a service", and the return files the sale under
            // the standard band whatever rate it actually carried.
            'tax_archetype' => $characteristics->archetype,
            // What a voluntary payment was paid ON. The two columns beside it are the derived answers; this
            // is what they were derived from, and keeping it is what lets a reader check the derivation
            // rather than take it. It is also the transaction line's reference to the thing it accompanied,
            // which a tip otherwise has no way of naming.
            'sold_alongside_archetype' => $characteristics->soldAlongside,
            'place_of_supply_rule' => $characteristics->placeOfSupply,
            // WHERE the buyer was, at the grain the obligation is owed at. Supplied rather than looked up,
            // like every other tax characteristic on this document and for the same reason: nothing in this
            // class is jurisdictional, and the place evidence belongs to the consuming application. What
            // the package guarantees is the other half — that an absent subdivision is counted as
            // `unknown` rather than attributed somewhere plausible.
            // A sale a special return declares names the member state whose return it is in, so a place a member folds
            // into itself is written as that member: Monaco as France, as the rate and the union test already read it.
            // Any other sale keeps the country the caller stated.
            'destination_country' => ($characteristics->oneStopShop === true || $characteristics->importScheme === true) && $characteristics->destinationCountry !== null
                ? UnionMembership::territoryOf($characteristics->destinationCountry)
                : $characteristics->destinationCountry,
            'destination_subdivision' => $characteristics->destinationSubdivision,
            // Whether the cross-border consumer return or the import scheme's return declares this sale. Each return
            // reads its flag and nothing else, so both are written from the placement the caller decided, never
            // inferred here from a country.
            'oss' => $characteristics->oneStopShop === true,
            'ioss' => $characteristics->importScheme === true,
            // Which supply of goods the platform is treated as making, and where the goods set out from. The seller's
            // document of the same sale writes both from the same classification, so the two cannot describe two
            // different supplies, and the records the platform keeps as the supplier read the start of the transport
            // from here.
            'deemed_supply' => $characteristics->deemedSupply,
            'goods_located_in' => $characteristics->goodsLocatedIn,
            'tax_rate_category' => $characteristics->rateCategory,
            // BT-72, the delivery date. Like the characteristics above, both renderers emit it and the column
            // is frozen against later change, so a term the issuer does not write here is missing from the
            // document for good.
            'delivered_on' => $characteristics->deliveredOn,
            // Why no tax was charged, where none was. It has to be stated rather than inferred, because the
            // renderer can only infer one of the two: with this absent it falls back to "reverse charge, or
            // nothing", so `SuppliedOutsideTheUnion` was unreachable — and with it EN 16931 category `G`.
            // An export to a third country could not be stated as one on any document this package issued,
            // while the renderer has been able to render it and a test proves so against a hand-built row.
            //
            // The two are not interchangeable and the difference is not cosmetic: a reverse-charged supply
            // is taxed, by the other party, and belongs in a return on both sides. An export placed outside
            // the union is taxed by nobody. Rendering the first where the second happened tells the recipient
            // to account for tax that nothing is owed on.
            'tax_exemption_reason' => $characteristics->exemptionReason,
            // And the flag beside it, set from the same statement. The renderers read a reverse charge from
            // either, but the readers that total sales read the flag alone: the booking export routes a
            // reverse-charged sale to its own account by it, and the distance-selling threshold leaves a
            // business sale out by it. Left unset, a reverse-charged sale booked as a domestic taxed one and
            // counted towards a threshold that is about consumers.
            'reverse_charge' => $characteristics->exemptionReason === TaxExemptionReason::ReverseCharge,
            // Which provider's reference that is. Frozen beside it because the two are one key: the charge
            // table is unique on the pair, and a reference on its own is a prefix rather than an identifier.
            // A document that stored only the reference could be matched to another provider's sale — and
            // the failure direction is a receipt that is never issued at all.
            'provider' => $provider,
            'settled_charge_reference' => $chargeReference,
            // The dedup key of a billing cycle, and null for anything that is not one. A one-off purchase
            // has no period to repeat, so it carries none and reads exactly as it always did.
            'settlement_period' => $period?->key(),
            // The same stretch at the document level, which is a separate statement from the line's and is
            // what EN 16931 asks for as BG-14. Both e-invoice writers render these columns; until this
            // assignment existed nothing filled them, so the term they emit was empty on every document the
            // package issued — the renderers were tested with rows built by hand, and a test that supplies
            // its own input cannot notice that nothing else does.
            'service_period_start' => $period?->startsOn(),
            'service_period_end' => $period?->endsOn(),
            // The platform sells to the buyer in this regime, so it is the seller named here — the mirror of
            // the settlement, where the merchant is.
            'seller' => $this->platformParty(),
            // Empty rather than null for a lower tier: the document has a buyer side, it just carries no
            // identity. Null would read as "not yet filled in", which invites somebody to fill it in.
            'buyer' => $buyer ?? [],
            // The line states the stretch it covers when there is one. Additive and absent otherwise, so a
            // document without a period renders byte-for-byte what it always did — the EN 16931 period terms
            // appear only when a period was actually supplied over time.
            'lines' => [array_filter([
                'description' => $lineDescription ?? ($period instanceof ServicePeriod
                    ? DocumentLineTexts::forSubscriptionPeriod($locale)
                    : DocumentLineTexts::forPurchase($locale)),
                'quantity' => 1,
                'unit' => 'C62',
                'unit_price_minor' => $net->minorUnits,
                'net_minor' => $net->minorUnits,
                'tax_rate' => $rateBps / 100,
                'period_start' => $period?->startsOn(),
                'period_end' => $period?->endsOn(),
            ], $this->isStated(...))],
        ]), $chargeReference, $provider);
    }

    /**
     * Whether a field of a receipt's line is stated: a line leaves out what it does not state.
     *
     * @param  mixed  $value  a field of the line, of whatever type the field has
     */
    private function isStated(mixed $value): bool
    {
        return $value !== null;
    }

    /**
     * The buyer's document in a sale of goods the platform is treated as supplying itself.
     *
     * The platform received the goods from the seller and supplies them to the buyer (Art. 14a VAT Directive), so it
     * is the supplier named here, and the document states the full price the buyer paid with the tax of the member
     * state the decision placed the supply in. It is dated to the moment the payment was accepted, at which the tax
     * arises (Art. 66a), and states that moment as the date of supply, as the seller's document of its own supply
     * does. Its number comes from the buyer receipt series, and a repeated charge reference returns the document
     * already written, as {@see self::issue()} does for every buyer's receipt.
     *
     * ## Which document
     *
     * A deemed supply is declared under the Union scheme or the import scheme, and a receipt for it is then not
     * required and follows the rules of the member state of identification (Art. 219a). The tier is decided by
     * {@see FanReceiptTierResolver} as for any purchase, which gives the simplified receipt to a small domestic
     * purchase only. The same line is held here for a caller that chose the tier itself: a distance sale crosses a
     * border, so it gets a payment record or the full invoice the buyer asks for. The import scheme number appears
     * on no document of the buyer: the platform is named with its own invoicing details from `billing.company`.
     *
     * @param  ?array<string, mixed>  $buyer  the buyer's details, permitted only for a full invoice
     * @param  ?string  $goods  the goods as the consignment describes them, which the line names: the platform is
     *                          their supplier, and its records describe what it supplied
     */
    public function issueDeemedSupplyOfGoods(
        Model $buyerOwner,
        FanReceiptTier $tier,
        DeemedSupplyOfGoodsTax $tax,
        ?string $chargeReference = null,
        ?array $buyer = null,
        ?string $provider = null,
        ?string $goods = null,
    ): InvoiceRecord {
        if ($tier === FanReceiptTier::Simplified && $tax->distanceSale()) {
            throw new InvalidArgumentException(
                'A distance sale of goods gets no simplified receipt: that is the tier of a small domestic purchase, '
                .'and a distance sale crosses a border. Issue a payment record, or the full invoice the buyer asks for.'
            );
        }

        return $this->write(
            buyerOwner: $buyerOwner,
            tier: $tier,
            gross: $tax->gross,
            taxRateBps: $tax->rateBps,
            soldOn: $tax->taxPoint,
            chargeReference: $chargeReference,
            buyer: $buyer,
            period: null,
            characteristics: $tax->characteristics(),
            provider: $provider,
            lineDescription: $goods,
        );
    }

    /**
     * The platform's commission invoice to the seller — the second intermediation supply, and the half that
     * was missing.
     *
     * ## What was wrong before this existed
     *
     * Under intermediation the package drew exactly one commission number, and the document it belonged to
     * was owned by the buyer. The platform withheld a commission from the seller and invoiced it nowhere: a
     * taxable supply made and not documented, and a seller holding no document for the tax on money kept
     * from them. Three places in the package already described this invoice as existing — the regime enum,
     * the shipped configuration, and `SellerReportingPeriod` — which is why its absence read as a design.
     *
     * ## What this document is, and what it deliberately is not
     *
     * The platform is the seller of this supply and the merchant is its recipient. That is the opposite of
     * the mediated sale, where the merchant sells to the buyer and the platform arranges it — and it is why
     * this document, like the buyer-side commission invoice, carries the regime and not a seller-of-record
     * posture: the posture states who sells the sale, and answering it here would make the document
     * contradict itself.
     *
     * The taxable base is the commission alone. The mediated sale is the merchant's supply and appears
     * nowhere on it — stating it would put somebody else's turnover on the platform's invoice.
     *
     * Through `issueOnce()` from the first line it existed, which is the whole reason this was built after
     * the repeat guard rather than beside it: a second issuer that drew its number unconditionally would
     * have reproduced the burnt-number defect in a fresh place.
     */
    public function issueSellerCommission(
        Model $sellerOwner,
        Money $feeGross,
        int $feeRateBps,
        CarbonImmutable $soldOn,
        ?string $chargeReference = null,
        ?string $provider = null,
    ): InvoiceRecord {
        // No role-guard call here, deliberately. Both arguments would be constants at this call site, so the
        // guard could never refuse and the branch could never run — a check that cannot fail is a line
        // somebody later reads as protection. The refusal that matters happens earlier, in
        // `SellerFeeCalculator::feeFor()`, where the regime is a parameter and a commission chain really can
        // arrive.
        [$feeNet, $feeTax] = $feeGross->baseFromMarkup($feeRateBps);

        // The merchant is the recipient of this invoice and is named as its buyer, from the resolver the marketplace
        // binds for its merchants, before a number is drawn. Unbound, the resolver refuses rather than let an invoice
        // out that names nobody, as it does for a self-billed document.
        $merchant = $this->merchantParty->partyFor($sellerOwner)->toArray();
        $locale = LineDescriptions::languageFor($sellerOwner);

        return $this->issueOnce(
            $sellerOwner,
            null,
            fn (): InvoiceRecord => InvoiceRecord::model()::query()->create([
                'owner_type' => $sellerOwner->getMorphClass(),
                'owner_id' => $sellerOwner->getKey(),
                'number' => $this->numbers->allocate(DocumentSeries::CommissionInvoice, $soldOn->year),
                'currency' => $feeGross->currency,
                'status' => InvoiceStatus::Open,
                'issued_at' => $soldOn,
                'locale' => $locale,
                // The commission alone, on every figure. The mediated sale is the merchant's supply: putting
                // its gross in the total here would state somebody else's turnover on the platform's invoice.
                'subtotal_minor' => $feeNet->minorUnits,
                'tax_minor' => $feeTax->minorUnits,
                'total_minor' => $feeGross->minorUnits,
                'tax_rate_bps' => $feeRateBps,
                'supply_regime' => SupplyRegime::Intermediation,
                'document_series' => DocumentSeries::CommissionInvoice,
                'settled_charge_reference' => $chargeReference,
                'provider' => $provider,
                'seller' => $this->platformParty(),
                'buyer' => $merchant,
                'lines' => [
                    [
                        'description' => DocumentLineTexts::forCommission($locale),
                        'quantity' => 1,
                        'unit' => 'C62',
                        'unit_price_minor' => $feeNet->minorUnits,
                        'net_minor' => $feeNet->minorUnits,
                        // A line's rate is a percentage, as every other writer here hands it over: the basis
                        // points went onto the documents as 1900 %.
                        'tax_rate' => $feeRateBps / 100,
                    ],
                ],
            ]),
            $chargeReference,
            $provider,
            DocumentSeries::CommissionInvoice,
        );
    }

    /**
     * The cycle's document, returning the one already issued rather than drawing a second number for it.
     *
     * ## Two different repeats, and only one of them is common
     *
     * A payment event that arrives twice, one after the other, is the normal thing these paths exist for —
     * a provider redelivers, a billing run is retried. That repeat is recognized by reading, before anything
     * is written and before a number is drawn, and it is the reason this method is asked before `issue()`
     * builds a row.
     *
     * Two deliveries arriving at the same time are a different case: both read, both find nothing, both
     * write, and the unique index on (owner, series, period) refuses the second. That refusal is what makes
     * "one cycle, one document" true rather than hoped for, and it is left to surface. The provider records
     * a failed delivery and sends the event again, and the resend takes the read path above and gets the
     * document. So the outcome of the race is still exactly one document, arrived at one delivery later.
     *
     * ## Why the loser is not quietly handed the winner's document instead
     *
     * That was built, and it cannot be done portably. Absorbing the violation means reading the winner back
     * after a failed insert, and the two engines this package is proven on demand opposite things — neither
     * of them visible on SQLite:
     *
     * - **Postgres** refuses every further statement in a transaction once one has failed ("current
     *   transaction is aborted"), so the recovery read is itself refused unless a rollback comes first.
     * - **MySQL** does not need that rollback and would not reliably permit it: measured on 8.4, the
     *   rollback `DB::transaction()` performs comes back "SAVEPOINT trans2 does not exist", and that
     *   PDOException then replaces the violation being absorbed. It only appears when the call is nested
     *   inside another transaction — the shape a careful consumer produces, and the shape every test has.
     *
     * A mechanism whose failure mode is "works alone, breaks inside your transaction" is worse than the
     * plain refusal it was meant to soften, because it fails where somebody took care. The read above
     * removes the common repeat; the rare one is a retry, which providers already do.
     *
     * A periodless document repeats on its charge reference instead, and that is not a nicety. A document with
     * no period is not a cycle, and it can still repeat: a routed one-time sale has no period and is
     * redelivered. Providers retry, and a webhook arriving twice would draw a second number for the same sale,
     * a second document that cannot be taken back.
     *
     * Matched on `settled_charge_reference` because that is the value the sale itself states — the same
     * anchor the settlement side already uses, rather than a second notion of "the same sale".
     *
     * ## And on the provider beside it, because the reference alone is not a key
     *
     * `billing_merchant_charges` is unique on `(provider, charge_reference)`, and the counter that reads it
     * says so six times in its own words: never the reference alone, which is unique only per provider.
     * This lookup did use the reference alone — so on an installation with two drivers, a sale whose
     * reference happened to collide with another provider's would find that sale's document and issue
     * none of its own. The buyer gets no receipt and nothing turns red: a repeat and a collision are
     * indistinguishable to a query that cannot see which provider either belongs to.
     *
     * Latent today, because exactly one driver ships. It arms itself the day a second one does.
     *
     * A caller that names no provider is matched on the reference alone, as before. That is a real
     * fallback and not an equivalent one: it is sound on a single-driver installation and nowhere else,
     * which is why it is said here rather than left as a default that looks total.
     *
     * A caller that does name one also matches a document that recorded none, and that direction is the
     * upgrade. Every receipt a marketplace issuer wrote before the provider was frozen carries null, so a strict pair match
     * would stop recognizing them the moment this shipped — and the failure would be a second document
     * drawn for a sale that already had one, from a series that must have no gaps. A null row can only have
     * been written while the installation recorded no provider at all, which is before a second driver
     * existed, so it belongs to whichever one there was.
     *
     * With neither a period nor a reference there is nothing to recognize a repeat by, and the write stands.
     *
     * @param  Closure(): InvoiceRecord  $issue
     */
    private function issueOnce(
        Model $buyerOwner,
        ?ServicePeriod $period,
        Closure $issue,
        ?string $chargeReference = null,
        ?string $provider = null,
        DocumentSeries $series = DocumentSeries::BuyerReceipt,
    ): InvoiceRecord {
        if (! $period instanceof ServicePeriod) {
            if ($chargeReference === null || $chargeReference === '') {
                return $issue();
            }

            $existing = $this->buyerDocuments($buyerOwner, $series)
                ->where('settled_charge_reference', $chargeReference)
                ->when(
                    $provider !== null && $provider !== '',
                    fn (Builder $q): Builder => $q->where(
                        fn (Builder $pair): Builder => $pair->where('provider', $provider)->orWhereNull('provider'),
                    ),
                )
                ->when(
                    $provider !== null && $provider !== '',
                    // The exact match first. Admitting NULL rows is what carries the upgrade, and it also
                    // makes a legacy row a candidate for a provider it may not belong to -- with `orderBy('id')`
                    // alone the older row has the smaller id and wins against the document that names this
                    // provider outright. That is the collision this scoping was written to prevent, arriving
                    // through the fallback that was meant to be harmless.
                    fn (Builder $q): Builder => $q->orderByRaw('case when provider = ? then 0 else 1 end', [$provider]),
                )
                // A deterministic order at all, which this lacked entirely: `first()` over an unordered
                // result decides whether a number is drawn from a gapless series, and the database is under
                // no obligation to answer the same way twice.
                ->orderBy('id')
                ->first();

            return $existing instanceof InvoiceRecord ? $existing : $issue();
        }

        $existing = $this->documentFor($buyerOwner, $period)
            ?? $this->documentCovering($buyerOwner, $period);

        return $existing instanceof InvoiceRecord ? $existing : $issue();
    }

    /** This exact cycle's document, matched on the key the cycle itself states. */
    private function documentFor(Model $buyerOwner, ServicePeriod $period): ?InvoiceRecord
    {
        return $this->buyerDocuments($buyerOwner)
            ->where('settlement_period', $period->key())
            ->first();
    }

    /**
     * A document already issued for a longer stretch that swallows this cycle whole.
     *
     * ## The case, and it doubles the tax without breaking anything
     *
     * A term paid up front is one document for the whole year, dated in the month the money arrived. If a
     * scheduler then walks that subscription's cycles — which is what a scheduler does — every month asks for
     * a document of its own, and the key lookup above says no such document exists. It is right: the prepaid
     * document's key is the whole term, the cycle's key is one month, and the unique index cannot see that
     * one contains the other either.
     *
     * Measured on this package before this method existed: a prepaid year plus its twelve cycles produced
     * thirteen documents and 37.96 of tax where 19.00 was owed. Nothing about any single one of them looks
     * wrong — each states a real period and a correct amount. The error is only in the sum, which no document
     * carries and no reader is looking at.
     *
     * ## Why this cannot collide with the identity lookup above
     *
     * It looks like it should need a guard against matching the cycle's own document — the bounds are equal
     * there, so a containment test finds it. It does not need one, and a clause requiring the cover to be
     * strictly wider was built and removed: neutralizing it failed no test, because it could not change an
     * answer. `ServicePeriod::key()` is derived from the two dates and the subject, so "same bounds, same
     * subject" and "same key" are one statement, and the key lookup has already returned that document before
     * this runs.
     *
     * A guard that cannot change an outcome reads in the test output exactly like a guard that works, which
     * is the reason it is gone rather than kept for comfort.
     *
     * A cycle that falls after the prepaid term is not covered and is issued normally, so a subscription that
     * was prepaid for a year and then continues monthly keeps billing.
     */
    private function documentCovering(Model $buyerOwner, ServicePeriod $period): ?InvoiceRecord
    {
        return $this->buyerDocuments($buyerOwner)
            ->whereNotNull('service_period_start')
            ->whereNotNull('service_period_end')
            // `whereDate`, not a plain comparison against the date string, and on SQLite the difference is a
            // whole month. The columns are `date` casts, and SQLite, which has no date type, keeps the text the
            // cast serializes with the connection's datetime format: "2026-01-01 00:00:00". Compared against
            // the bare "2026-01-01" a string comparison finds it greater — the longer string wins on the shared
            // prefix — so the one cycle whose start equals the term's start slips through while every later
            // month matches. MySQL and PostgreSQL keep the date alone in a `date` column, and `whereDate`
            // compares the date on all three. Measured on SQLite: a prepaid year plus its cycles left exactly
            // the January document behind, which is the least suspicious possible number of escapees.
            ->whereDate('service_period_start', '<=', $period->from)
            ->whereDate('service_period_end', '>=', $period->to)
            ->orderBy('id')
            ->get()
            // A term covers the cycles of the subscription it was billed for, and no other. A buyer can hold two
            // subscriptions over the same stretch, and a year paid for one says nothing about the months of the
            // other, so the subject is read off the stored key and has to be the cycle's own.
            ->first(
                static fn (InvoiceRecord $document): bool => ServicePeriod::subjectOfKey($document->settlement_period) === $period->subject,
            );
    }

    /**
     * This owner's documents in one series, and the narrowing is the point.
     *
     * A creator's settlement for the same month carries a period too, and matching on the period alone would
     * hand a buyer's billing run the creator's document.
     *
     * The series is a parameter, and that is the half of this fix nobody would have missed until it was too
     * late. It was hard-wired to the buyer receipt, so routing the intermediated issuer through the repeat
     * guard would have changed nothing: the lookup searched a series the commission document does not carry,
     * found nothing, and drew a second number anyway. It would have read as fixed in every test that only
     * checked for the absence of an exception.
     *
     * @return Builder<InvoiceRecord>
     */
    private function buyerDocuments(Model $buyerOwner, DocumentSeries $series = DocumentSeries::BuyerReceipt): Builder
    {
        return InvoiceRecord::model()::query()
            ->where('owner_type', $buyerOwner->getMorphClass())
            ->where('owner_id', $buyerOwner->getKey())
            ->where('document_series', $series->value);
    }

    /**
     * The buyer's document for a sale the platform only arranged.
     *
     * The buyer paid one amount and it contains two very different things. The goods are a supply between
     * two users that the platform is not part of; the fee is the platform's own service to the buyer. Only
     * the second carries tax here — stating tax on the whole amount would charge the buyer tax on a private
     * sale, and a stated tax is owed by whoever stated it whether or not it was ever due.
     *
     * It is issued in the commission-invoice role, not the buyer-receipt role, and that is not a technicality.
     * A receipt says "here is what you bought from us". Under intermediation the buyer bought the goods from
     * another user; what they bought from the platform is the service. The document is therefore an invoice
     * for that service which also states what was collected on the seller's behalf — which is exactly what
     * happened, and is the only role the regime permits.
     *
     * The goods amount is on the document all the same. A receipt that showed only the fee would not
     * reconcile against what the buyer was actually charged, and the first thing anybody does with a receipt
     * is compare it to their bank statement.
     *
     * @param  Money  $goodsGross  what the buyer paid the seller — passing through, not the platform's
     * @param  Money  $feeGross  what the buyer paid the platform for arranging it
     * @param  ?array<string, mixed>  $buyer  the buyer's details — permitted only for a full invoice, as on every
     *                                        buyer's document
     */
    public function issueIntermediated(
        Model $buyerOwner,
        FanReceiptTier $tier,
        Money $goodsGross,
        Money $feeGross,
        int $feeRateBps,
        CarbonImmutable $soldOn,
        ?string $chargeReference = null,
        ?array $buyer = null,
    ): InvoiceRecord {
        $this->refuseBuyerBelowFullInvoice($buyer, $tier);

        if ($goodsGross->currency !== $feeGross->currency) {
            throw new InvalidArgumentException(
                'The goods and the fee were paid in one transaction and cannot be in two currencies; adding '
                .'them would produce a total in neither.'
            );
        }

        [$feeNet, $feeTax] = $feeGross->baseFromMarkup($feeRateBps);
        $locale = LineDescriptions::languageFor($buyerOwner);

        // Through the repeat guard, like every other buyer document — and the number is drawn inside the
        // closure, so a redelivery that finds an existing document never spends one. Writing directly meant
        // the number came first and the unique constraint second: a number gone from a gapless series with
        // no document behind it, which is the one failure a retry cannot heal.
        return $this->issueOnce(
            $buyerOwner,
            null,
            fn (): InvoiceRecord => InvoiceRecord::model()::query()->create([
                'owner_type' => $buyerOwner->getMorphClass(),
                'owner_id' => $buyerOwner->getKey(),
                'number' => $this->numbers->allocate(DocumentSeries::CommissionInvoice, $soldOn->year),
                'currency' => $feeGross->currency,
                'status' => InvoiceStatus::Open,
                'issued_at' => $soldOn,
                'locale' => $locale,
                // The taxable base is the fee alone. The goods are stated on the document but are not part of
                // what the platform is taxed on, because they are not the platform's supply.
                'subtotal_minor' => $feeNet->minorUnits,
                'tax_minor' => $feeTax->minorUnits,
                'total_minor' => $goodsGross->minorUnits + $feeGross->minorUnits,
                'tax_rate_bps' => $feeRateBps,
                'fan_gross_minor' => $goodsGross->minorUnits + $feeGross->minorUnits,
                'supply_regime' => SupplyRegime::Intermediation,
                // No posture on this one, and the omission is the answer rather than the same gap one document
                // over. The posture states who sells the sale toward the buyer, and under intermediation that is
                // the merchant. This document is not the sale: it is the platform's own invoice for arranging
                // it, and its seller is correctly the platform. Deriving the posture from the regime here would
                // therefore make the document contradict itself -- which the seller guard says out loud, and
                // which is how this was found rather than shipped.
                //
                // Same shape as `SelfBillingEngine`, which leaves the posture off a self-billed document because
                // that one names the creator as seller. In both cases the regime is the field the document can
                // carry cleanly and the posture is not.
                'document_series' => DocumentSeries::CommissionInvoice,
                'receipt_tier' => $tier,
                'settled_charge_reference' => $chargeReference,
                'seller' => $this->platformParty(),
                'buyer' => $buyer ?? [],
                'lines' => [
                    [
                        'description' => DocumentLineTexts::forPurchase($locale),
                        'quantity' => 1,
                        'unit' => 'C62',
                        'unit_price_minor' => $goodsGross->minorUnits,
                        'net_minor' => $goodsGross->minorUnits,
                        // No rate at all rather than zero: zero states that tax was considered and came to
                        // nothing, which is a claim about a supply the platform did not make.
                        'tax_rate' => null,
                    ],
                    [
                        'description' => DocumentLineTexts::forServiceFee($locale),
                        'quantity' => 1,
                        'unit' => 'C62',
                        'unit_price_minor' => $feeNet->minorUnits,
                        'net_minor' => $feeNet->minorUnits,
                        'tax_rate' => $feeRateBps / 100,
                    ],
                ],
            ]),
            chargeReference: $chargeReference,
            series: DocumentSeries::CommissionInvoice,
        );
    }

    /**
     * The full invoice a buyer asked for after they already had a receipt.
     *
     * A buyer's receipt is restated, and so is the platform's invoice to the buyer of an intermediated sale, each in
     * its own series. The second states the fee the buyer paid the platform beside the goods it passed on, and a
     * buyer who needs their details on it, a business deducting the tax on the fee, asks for it the same way.
     *
     * Not routed through the repeat guard, and deliberately so — this is the one entry point that is supposed
     * to draw a fresh number. It restates a sale a buyer already has a document for, and a second document
     * for one sale is the whole point of it. Of the direct writes to the number series, this is the one that
     * draws a fresh number on purpose.
     *
     * It is a real document with its own number stating the same sale, and the receipt the buyer already
     * holds is left exactly as it was: reaching back to change an issued document is precisely what a
     * numbered series exists to prevent, and a buyer who kept their copy would find it disagreeing with ours.
     *
     * It is marked as a restatement, because two documents now describe one sale. Everything that sums
     * documents skips a restatement — otherwise the sale is declared twice and tax is reported that nobody
     * ever took.
     *
     * @param  array<string, mixed>  $buyer  the details collected at the request, which did not exist before it
     */
    public function reissueAsFullInvoice(
        InvoiceRecord $receipt,
        array $buyer,
        CarbonImmutable $requestedOn,
    ): InvoiceRecord {
        if ($receipt->isReissue()) {
            throw new InvalidArgumentException(
                'That document is itself the full invoice issued for an earlier receipt; asking again would '
                .'produce a chain of restatements of one sale. Re-send the existing one.'
            );
        }

        // Only a buyer's document that is short of a full invoice is restated: a buyer's receipt, or the platform's
        // invoice to the buyer of an intermediated sale. Any other document has a buyer who already holds a full
        // one, or is no buyer's document at all.
        if (! $this->issuedToTheBuyer($receipt) || $receipt->receipt_tier === FanReceiptTier::FullInvoice) {
            throw new InvalidArgumentException(
                "Invoice {$receipt->number} is not a buyer's receipt short of a full invoice, so there is no "
                .'full invoice to issue for it.'
            );
        }

        // Everything that decided how the sale was taxed comes across unchanged, and it is taken from the
        // frozen list rather than typed again here. A restatement that lost the destination, the rate
        // category or the exemption reason would describe a different supply to the one person who asked
        // for a document they could rely on.
        $carried = [];

        foreach (InvoiceRecord::FROZEN_SCALARS as $column) {
            if (in_array($column, self::RESTATED_DIFFERENTLY, true)) {
                continue;
            }

            $carried[$column] = $receipt->getAttribute($column);
        }

        // One full invoice per receipt. Two requests for it, a double click or a retry, are serialized on the
        // receipt's row, and the second is answered with the invoice the first issued rather than with a second
        // numbered document stating the same tax.
        // From the series of the document it restates: an intermediated sale's invoice is the platform's commission
        // invoice, and its restatement is one too.
        $series = $receipt->document_series === DocumentSeries::CommissionInvoice ? DocumentSeries::CommissionInvoice : DocumentSeries::BuyerReceipt;

        return $receipt->getConnection()->transaction(function () use ($receipt, $carried, $buyer, $requestedOn, $series): InvoiceRecord {
            InvoiceRecord::model()::query()->whereKey($receipt->getKey())->lockForUpdate()->first();

            $issued = InvoiceRecord::model()::query()->where('reissue_of_invoice_id', $receipt->getKey())->first();

            if ($issued instanceof InvoiceRecord) {
                return $issued;
            }

            return InvoiceRecord::model()::query()->create([
                ...$carried,
                'owner_type' => $receipt->owner_type,
                'owner_id' => $receipt->owner_id,
                'number' => $this->numbers->allocate($series, $requestedOn->year),
                'issued_at' => $requestedOn,
                'delivered_on' => self::restatedSupplyDate($receipt),
                'currency' => $receipt->currency,
                'status' => $receipt->status,
                'document_series' => $series,
                'receipt_tier' => FanReceiptTier::FullInvoice,
                'reissue_of_invoice_id' => $receipt->id,
                'seller' => $receipt->seller,
                'buyer' => $buyer,
                'lines' => $receipt->lines,
            ]);
        });
    }

    /**
     * The date of supply a restatement of this receipt states: the one it recorded, or else the day of the sale.
     *
     * A receipt is issued on the day of the sale, so its date of issue is that day. A restatement is issued later and
     * carries its own date of issue, which would leave the day of the sale off the document. A receipt that covers a
     * period states the period instead and gets no single day.
     */
    public static function restatedSupplyDate(InvoiceRecord $receipt): ?CarbonInterface
    {
        if ($receipt->delivered_on instanceof CarbonInterface) {
            return $receipt->delivered_on;
        }

        return $receipt->service_period_start === null ? $receipt->issued_at : null;
    }

    /**
     * Buyer details belong only on a full invoice.
     *
     * @param  ?array<string, mixed>  $buyer
     */
    private function refuseBuyerBelowFullInvoice(?array $buyer, FanReceiptTier $tier): void
    {
        if ($buyer !== null && $tier !== FanReceiptTier::FullInvoice) {
            throw new InvalidArgumentException(
                'Buyer details belong only on a full invoice, which is issued when the buyer asks for one. '
                .'A simplified receipt or a payment record carries none — holding them there would be '
                .'collection with no ground, and in a commission chain it would also disclose the buyer and '
                .'the merchant to each other. Drop them at the call site rather than here, so the decision '
                .'stays where somebody made it.'
            );
        }
    }

    /**
     * Whether a document was issued to the buyer of a sale: a buyer's receipt, or the platform's invoice for the fee of
     * an intermediated sale, which carries the buyer's receipt tier. The platform's commission invoice to a seller
     * carries none.
     */
    private function issuedToTheBuyer(InvoiceRecord $document): bool
    {
        if ($document->document_series === DocumentSeries::BuyerReceipt) {
            return true;
        }

        return $document->document_series === DocumentSeries::CommissionInvoice
            && $document->supply_regime === SupplyRegime::Intermediation
            && $document->receipt_tier instanceof FanReceiptTier;
    }

    /** @return array<string, ?string> */
    private function platformParty(): array
    {
        $company = $this->config->get('billing.company');

        return Party::fromArray(is_array($company) ? $company : [])->toArray();
    }
}
