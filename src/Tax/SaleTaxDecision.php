<?php

declare(strict_types=1);

namespace Pushery\Billing\Tax;

use Carbon\CarbonImmutable;
use Pushery\Billing\Contracts\TaxCalculator;
use Pushery\Billing\Enums\PlaceOfSupplyRule;
use Pushery\Billing\Enums\TaxArchetype;
use Pushery\Billing\Enums\TaxExemptionReason;
use Pushery\Billing\Enums\TaxRateCategory;
use Pushery\Billing\Exceptions\GrossPriceNotSplittable;
use Pushery\Billing\Exceptions\PointOfSaleUnknown;
use Pushery\Billing\Exceptions\ProductNotClassified;
use Pushery\Billing\Marketplace\ProductClassifier;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\ServicePeriod;
use Pushery\Billing\ValueObjects\SupplyPlacement;
use Pushery\Billing\ValueObjects\TaxContext;
use Pushery\Billing\ValueObjects\TaxonomyCell;

/**
 * The one place a sale's tax is decided, returning every fact a document must freeze.
 *
 * ## Why this class exists at all
 *
 * Everything it composes was already built, tested and correct — and none of it was ever called. The rate
 * calculator had no call site in the package; the place resolver was reached only from tests; no issuing
 * path ever wrote which country a sale was taxed in. Meanwhile every document took its rate as a bare
 * integer from whoever happened to be calling.
 *
 * That arrangement has a specific consequence, and it is worse than "a feature is missing": every guard the
 * package contains — the destination rate, the reduced band, the reverse-charge zero, the refusal of an
 * unknown country — is bypassed the moment somebody passes `1900` along. The machinery was not wrong. It
 * was not consulted.
 *
 * ## What it returns, and why all of it together
 *
 * A rate on its own is not enough to issue a document or file a return. Which country the tax belongs to,
 * whether the buyer accounts for it instead, and whether the sale belongs in a cross-border consumer
 * scheme are separate answers that travel with it — and separated, they drift. A sale can carry a perfectly
 * correct rate and still be reported into a scheme it does not belong to, which corrupts a whole return
 * rather than one line, with nothing on the document looking wrong.
 *
 * ## It decides; it does not remember
 *
 * Nothing here writes to the database. The caller freezes what it returns onto the document, because the
 * document is what a reader validates years later — and a decision that lives only in a service is a
 * decision nobody can audit.
 */
final readonly class SaleTaxDecision
{
    public function __construct(
        private TaxCalculator $calculator,
        private ProductClassifier $classifier,
        private PlaceOfSupplyResolver $places,
        private TaxPoint $taxPoint,
    ) {}

    /**
     * Decide the tax on one sale.
     *
     * @param  Money  $net  the amount before tax
     * @param  TaxContext  $buyer  what is known about the buyer: country, VAT id and whether it was validated
     * @param  ServicePeriod|null  $period  the period supplied, where the sale has one; a one-off has none
     * @param  CarbonImmutable|null  $paidOn  when the money arrived, which decides the point under a receipt basis
     * @param  TaxArchetype|null  $soldAlongside  for an archetype that takes its treatment from something
     *                                            else — a tip, a fan-chosen top-up — what it was paid ON
     * @param  string|null  $soldAt  the country a sale made in person is made in, as a two-letter code; null
     *                               for a sale that is not made at a point of sale
     * @param  bool  $belowDistanceSaleThreshold  whether the seller is below the distance-sale threshold this year,
     *                                            which keeps a supply the product places at the buyer taxed at the
     *                                            seller (Art. 59c of the VAT Directive)
     */
    public function decide(
        TaxArchetype $archetype,
        Money $net,
        TaxContext $buyer,
        ?ServicePeriod $period = null,
        ?CarbonImmutable $paidOn = null,
        ?TaxArchetype $soldAlongside = null,
        ?string $soldAt = null,
        bool $belowDistanceSaleThreshold = false,
    ): SaleTaxFacts {
        // The product's own rule first — a download is placed differently from a live one-to-one session —
        // and then the buyer's status has its say over it. The order matters: reading the product last would
        // give a consumer answer for a validated business.
        //
        // Asked through the classifier rather than the taxonomy directly, so that an archetype which
        // delegates gets its answer from what it was sold alongside. The merge belongs there and only there:
        // a second copy of "take the delegated cells from the reference" is the one quantity, two derivations
        // that this package keeps paying for. The classifier also raises the refusal for a delegating
        // archetype that arrives without its reference.
        $classification = $this->classifier->classify($archetype, $soldAlongside);
        $placeCell = $classification->placeOfSupply;

        // Sold in person, a product whose taxonomy names an in-person place takes it. One that names none is
        // placed as it would be online, because the channel does not move every supply: a session paid at
        // the counter is still a service to whoever receives it.
        $soldAt = $soldAt === null ? null : $this->pointOfSale($soldAt);

        if ($soldAt !== null && $classification->placeOfSupplyInPerson instanceof TaxonomyCell) {
            $placeCell = $classification->placeOfSupplyInPerson;
        }

        // One archetype is refused here.
        //
        // A tip is answerable: it takes its placement from what it was paid on, which `$soldAlongside` names.
        // A delegating archetype is resolved by the classifier from its reference, or refused there, and a
        // reference that itself delegates is refused one level down. So a delegated cell never comes back
        // out, and a branch for it here would be dead code wearing a guard's clothes, which reads as the place
        // the rule lives.
        //
        // A multi-purpose voucher stays refused unconditionally, and no reference argument can change that:
        // it has no treatment at all until redemption, so answering would mean inventing a redemption that
        // has not happened. The refusal is this package's own exception, which tells whoever called
        // `decide()` what to do; a `LogicException` from deep inside a value object would speak only to
        // whoever maintains this package.
        if ($placeCell->isDeferred()) {
            throw ProductNotClassified::deferredUntilRedemption($archetype->value);
        }

        $productRule = $placeCell->value();

        // The taxonomy cell is deliberately untyped — it carries whatever a jurisdiction put in it. A cell
        // that does not hold a place rule is a profile defect, and treating it as "destination" would hide
        // that defect behind a plausible answer on every invoice.
        if (! $productRule instanceof PlaceOfSupplyRule) {
            throw ProductNotClassified::forPlaceOfSupply($archetype->value);
        }

        // Below the distance-sale threshold, a supply the product places at the buyer stays where the seller is.
        // Only that rule moves: a supply placed at the seller or at a point of sale is placed there either way,
        // and a validated business moves the place to itself before the product's rule is read at all.
        if ($belowDistanceSaleThreshold && $productRule === PlaceOfSupplyRule::Destination) {
            $productRule = PlaceOfSupplyRule::Domestic;
        }

        // The band follows from what was sold, exactly as the place does, so it comes from the same
        // classification and replaces whatever band the buyer's context carried. That band could not say
        // whether anybody chose it: its default is the standard band, and read as an answer it charged a
        // reduced-band product the standard rate while the document beside it stated the reduced band.
        $band = $classification->rateCategory->fixedAnswerOf(TaxRateCategory::class);

        if (! $band instanceof TaxRateCategory) {
            throw ProductNotClassified::forRateCategory($archetype->value);
        }

        $buyer = $buyer->withRateCategory($band);

        $placement = $this->places->place($productRule, $buyer);
        $context = $this->places->taxContextFor($productRule, $buyer, $soldAt);

        // Decided before the rate is asked for, which is the whole change. The tax point was already being
        // worked out here — it just arrived after the calculation and went straight into the facts, so the
        // rate came from the moment the code ran rather than the moment the supply was taxed. The law binds
        // it the other way round (Art. 93 VAT Directive), and on an installation with a rate history the two
        // are different numbers.
        //
        // Absent a period there is nothing to place — a one-off is taxed when it happens — and the context
        // then carries null, which takes the undated answer rather than inventing today.
        //
        // The rate is read on the day the tax point names for it: the tax point itself, or, in a country that binds the
        // rate to the moment a supply is carried out, the period's last day (see TaxPoint::ratesAtExecution()).
        $taxPoint = $period instanceof ServicePeriod
            ? $this->taxPoint->decideFor($period, $paidOn ?? $period->from, $context->countryCode)
            : null;

        $taxed = $context->at($taxPoint->rateOn ?? $taxPoint?->on);
        $tax = $this->calculator->calculate($net, $taxed);

        return new SaleTaxFacts(
            tax: $tax,
            placement: $placement,
            // The country the document states, which is the one the tax belongs to — not necessarily the
            // buyer's. A seller-placed supply to a foreign consumer is taxed at home, and a document naming
            // the buyer's country there would report it into a return that never owed it.
            country: $this->places->documentCountryFor($productRule, $buyer),
            rateBps: $this->rateBpsOf($net, $tax),
            rateCategory: $context->rateCategory,
            exemption: $this->exemptionFor($net, $tax, $placement, $buyer),
            // Decided here rather than left to the caller, for the same reason the rate is: this is the one
            // place a sale's tax is settled, and a tax point worked out somewhere else is a second answer to
            // a question that must have exactly one. It is the same value the rate was asked for above,
            // computed once — a second call here would be a second answer to that same question.
            taxPoint: $taxPoint,
            appliedRateBps: $this->appliedRateBpsFor($taxed, $net->currency),
        );
    }

    /**
     * The rate the regime applies to this context, in basis points, read off the calculator.
     *
     * The calculator answers with an amount and never with a rate, so the rate is asked for on an amount large
     * enough that rounding cannot move it: on a hundred thousand of the currency, a rate carried to two decimals
     * of a percent comes out exact. A regime that does not scale with the amount gives a rate that holds for the
     * probe alone, which is why the split of a gross price checks the rate against the net it gives.
     */
    private function appliedRateBpsFor(TaxContext $context, string $currency): int
    {
        return (int) round($this->calculator->calculate(Money::of(10_000_000, $currency), $context)->minorUnits / 1_000);
    }

    /**
     * Decide the tax on a sale whose buyer-facing total is what was chosen, not its net.
     *
     * A tip and a pay-what-you-want price arrive gross: the fan picks what they will pay, and the net is
     * whatever is left once the tax is taken out. Every other path in this package prices the other way
     * round, from a net the seller sets, and the difference is not cosmetic — inverting a rate is a
     * different operation from applying one, and doing it ad hoc at each call site is how two receipts for
     * the same amount stop agreeing.
     *
     * ## Why the rate is read back rather than looked up
     *
     * There is no rate table to consult here: the calculator answers with an amount and never with a rate. So the
     * calculator is asked once, on the gross, as a probe. The probe's tax is discarded, as it answers a question
     * about the wrong amount, but it says two things: whether this sale is taxed at all, and at which rate. The
     * rate is `appliedRateBps`, asked on an amount large enough that rounding cannot move it, and the gross is
     * split at that rate.
     *
     * Not at `rateBps` of the probe, which is the quotient of an already rounded tax and the gross: 19 % on 71.76
     * is 13.63 of tax and reads back as 18.99 %, and split at that rate the sale states a cent less tax than the
     * law asks for. Below about a hundred euro that happens to roughly one gross in seven.
     *
     * The quotient still has one use. A regime whose rate depends on the amount answers the large amount with a
     * rate this sale was not taxed at, and no net it gives agrees with the regime. There the gross is split at the
     * probe's quotient, the rate of an amount the size of the sale, and checked the same way.
     *
     * ## What is preserved, and what is checked
     *
     * `net + tax == gross`, exactly, always. That is the invariant with a person behind it: the fan agreed
     * to pay this total and a document whose parts do not add up to it is visibly wrong. `Money::baseFromMarkup`
     * guarantees it by taking the tax as the remainder rather than computing it a second time.
     *
     * What is then checked is whether the regime agrees: charged on the resulting net, does it produce the
     * tax the split implies? One minor unit of slack is allowed, because some totals genuinely have no exact
     * inverse in whole cents. Anything wider at both rates means the rate does not scale with the amount, and the
     * whole approach is void for that regime — so it refuses rather than shipping a number that looks right.
     *
     * @param  Money  $gross  what the buyer chose to pay, tax included
     * @param  TaxArchetype|null  $soldAlongside  what a delegating archetype was paid on
     * @param  string|null  $soldAt  the country a sale made in person is made in
     * @param  bool  $belowDistanceSaleThreshold  whether the seller is below the distance-sale threshold this year
     */
    public function decideOnGross(
        TaxArchetype $archetype,
        Money $gross,
        TaxContext $buyer,
        ?ServicePeriod $period = null,
        ?CarbonImmutable $paidOn = null,
        ?TaxArchetype $soldAlongside = null,
        ?string $soldAt = null,
        bool $belowDistanceSaleThreshold = false,
    ): SaleTaxFacts {
        // The probe. Its own tax is meaningless — it is the tax on a number nobody is paying — but it says whether
        // the regime taxes this buyer and this product at all, and at which rate.
        $probe = $this->decide($archetype, $gross, $buyer, $period, $paidOn, $soldAlongside, $soldAt, $belowDistanceSaleThreshold);

        // Nothing to strip out: an exempt, reverse-charged or untaxed sale, and one so small that its tax rounds
        // to nothing, has a net equal to its total.
        if ($probe->tax->isZero()) {
            return $probe;
        }

        // The statutory rate first, and the probe's quotient where the regime does not agree with it.
        foreach ([$probe->appliedRateBps, $probe->rateBps] as $rateBps) {
            [$net, $impliedTax] = $gross->baseFromMarkup($rateBps);

            $facts = $this->decide($archetype, $net, $buyer, $period, $paidOn, $soldAlongside, $soldAt, $belowDistanceSaleThreshold);

            // The one-cent tolerance is a property of inverting a rounded function, not a defect: for some
            // totals no whole-cent net reproduces them exactly.
            if (abs($facts->tax->minorUnits - $impliedTax->minorUnits) <= 1) {
                // The split's tax is what travels on, not the recomputed one. They differ by at most that cent,
                // and only one of the two adds back up to what the fan actually paid.
                return $facts->withTax($impliedTax);
            }
        }

        // A wider gap at both rates is a statement about the regime — that its rate is not linear in the amount —
        // and then no net answers this question at all.
        throw new GrossPriceNotSplittable($gross, $rateBps, $impliedTax, $facts->tax);
    }

    /**
     * Why this sale carried no tax, or null when it carried some.
     *
     * The calculator answers with an amount, and `Money::zero` is the same object whether the buyer accounts
     * for the tax or the supply is placed outside the union entirely. Those are different sentences on a
     * document and different lines in a return, so the reason is decided here — from the placement and the
     * profile's own union list — rather than inferred downstream from a number that cannot carry it.
     *
     * A zero net is not an exemption. Something free is taxable at nothing; saying it was exempt would put
     * an exemption note on a document that has no supply to exempt.
     */
    private function exemptionFor(Money $net, Money $tax, SupplyPlacement $placement, TaxContext $buyer): ?TaxExemptionReason
    {
        if ($net->isZero() || ! $tax->isZero()) {
            return null;
        }

        // Asked first because it is the narrower fact: a validated business elsewhere in the union accounts
        // for the tax itself. Checking the union membership first would call that supply an outbound one.
        // Would this regime have taxed anything at all? An installation configured for no tax returns zero
        // for every sale, and reading those zeros as exemptions would print a legal claim the operator never
        // made — "supplied outside the union" on a shop that does not compute VAT. So the question is
        // asked of the calculator itself, with the plainest domestic sale there is: if that is also zero, the
        // zero here says nothing about this supply, and there is no exemption to name.
        //
        // Asked rather than inferred from configuration, because the calculator is what actually answered.
        if (! $this->regimeCharges($net)) {
            return null;
        }

        // Asked first because it is the narrower fact: a validated business elsewhere in the union accounts
        // for the tax itself. Checking the union membership first would call that supply an outbound one.
        if ($placement->reverseCharge) {
            return TaxExemptionReason::ReverseCharge;
        }

        return $this->places->insideUnion($buyer->countryCode)
            ? null
            : TaxExemptionReason::SuppliedOutsideTheUnion;
    }

    /**
     * Whether this tax regime charges anything on an ordinary domestic consumer sale.
     *
     * The probe is deliberately the least exceptional sale the installation can make: its own country, a
     * consumer, no VAT id. Anything that comes back zero from that is a regime that does not tax, not a
     * supply that was relieved.
     */
    private function regimeCharges(Money $net): bool
    {
        $home = $this->places->sellerCountry();

        if ($home === null) {
            return false;
        }

        return ! $this->calculator->calculate($net, new TaxContext(countryCode: $home))->isZero();
    }

    /**
     * The rate the sale actually carried, in basis points, derived from what was charged.
     *
     * Taken from the two amounts rather than asked of the calculator a second time. A second question is a
     * second chance to get a different answer — and the figure that belongs on the document is the one the
     * buyer was charged, not the one a table would give if asked again.
     */
    private function rateBpsOf(Money $net, Money $tax): int
    {
        if ($net->isZero()) {
            return 0;
        }

        return (int) round($tax->minorUnits * 10_000 / $net->minorUnits);
    }

    /**
     * The point of sale as a country code, or a refusal.
     *
     * Read case-insensitively and nothing else: a code that is not two letters is not a place a rate can be
     * found for, and guessing one would tax the sale somewhere it was not made.
     */
    private function pointOfSale(string $soldAt): string
    {
        if (preg_match('/^[A-Za-z]{2}$/D', $soldAt) !== 1) {
            throw PointOfSaleUnknown::notACountry($soldAt);
        }

        return strtoupper($soldAt);
    }
}
