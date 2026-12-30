<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Support\Facades\Lang;
use Pushery\Billing\Catalogs\MeterCatalog;
use Pushery\Billing\Contracts\AddonCatalog;
use Pushery\Billing\Contracts\CycleAmountResolver;
use Pushery\Billing\Contracts\CycleLineDescriber;
use Pushery\Billing\Contracts\TierCatalog;
use Pushery\Billing\Invoicing\BooksZone;
use Pushery\Billing\Models\SubscriptionItem;
use Pushery\Billing\ValueObjects\BillingPeriod;
use Pushery\Billing\ValueObjects\MeteredComponent;
use Pushery\Billing\ValueObjects\TierIdentity;

/**
 * The text of every order line the package writes itself, in the language of the document that states it.
 *
 * A line freezes into the invoice, so it names what the catalog calls a thing rather than its key, and its fixed words
 * are in the language the document gets: the owner's preferred language where the owner names one, the application's
 * otherwise. A name nobody translates stays as the catalog has it, and a key no catalog knows stays as it is.
 *
 * @internal
 */
final readonly class LineDescriptions
{
    /** The width of the column an order line keeps its description in. */
    private const int LIMIT = 255;

    public function __construct(
        private TierCatalog $tiers,
        private AddonCatalog $addons,
        private MeterCatalog $meters,
        private Repository $config,
        private Container $container,
    ) {}

    /** The language a document for this owner is written in, and so are the lines it states. */
    public static function languageFor(?object $owner): string
    {
        $preferred = $owner instanceof HasLocalePreference ? $owner->preferredLocale() : null;

        return is_string($preferred) && $preferred !== '' ? $preferred : Lang::getLocale();
    }

    /** A line of a subscription's own: what its describer calls it, or else the catalog's name of its key. */
    public function forItem(SubscriptionItem $item, BillingPeriod $period, CycleAmountResolver $amounts, string $locale): string
    {
        $described = trim($this->describerOf($item, $amounts)?->describe($item, $period, $locale) ?? '');

        return $described === ''
            ? $this->forKey($item->plan_key, $item->subscription?->tier_key, $locale)
            : $this->fitted($described);
    }

    /**
     * What the catalog calls a key: a tier, an add-on or a meter, looked up in this order. A meter is read from the
     * tier given before any other, as the usage history reads it. A key no catalog knows stays as it is.
     */
    public function forKey(string $key, ?string $tier, string $locale): string
    {
        $label = $this->labelOf($key, $tier);

        return $this->fitted($label === null || trim($label) === '' ? $key : CatalogLabel::translate($label, $locale));
    }

    /** The plan line of a cycle: the name of the tier, or the word for a subscription where it is on none. */
    public function forPlan(?string $tier, string $locale): string
    {
        return $tier === null ? $this->text('billing::invoice.subscription', [], $locale) : $this->forKey($tier, $tier, $locale);
    }

    /** A plan line billed for the days each seat was held. */
    public function forSeatDays(string $name, int $days, string $locale): string
    {
        return $this->counted('billing::invoice.seat_days', $days, ['name' => $name], $locale);
    }

    /** The seats a change inside a paid period charges for the rest of it. */
    public function forSeatChange(string $tier, int $from, int $to, string $locale): string
    {
        return $this->counted('billing::invoice.seat_change', $to, ['name' => $this->forKey($tier, $tier, $locale), 'from' => $from], $locale);
    }

    /** The difference a change of tier inside a paid period charges for the rest of it. */
    public function forTierChange(string $tier, string $locale): string
    {
        return $this->text('billing::invoice.tier_change', ['name' => $this->forKey($tier, $tier, $locale)], $locale);
    }

    /** The line a coupon's discount is written as. */
    public function forDiscount(string $code, string $locale): string
    {
        return $this->text('billing::invoice.discount', ['code' => $code], $locale);
    }

    /** The fee for a late payment, named after the dunning step that raised it where the step has a name. */
    public function forLateFee(string $step, string $locale): string
    {
        $step = trim($step);

        return $step === ''
            ? $this->text('billing::invoice.late_fee', [], $locale)
            : $this->text('billing::invoice.late_fee_step', ['step' => CatalogLabel::translate($step, $locale)], $locale);
    }

    /** The line of the customer's credit spent on an order. */
    public function forCredit(string $locale): string
    {
        return $this->text('billing::invoice.credit_applied', [], $locale);
    }

    /** A payment the payer took back, with the period it had paid, in days of the books, where its order names one. */
    public function forPaymentTakenBack(?CarbonInterface $from, ?CarbonInterface $to, string $locale): string
    {
        if (! $from instanceof CarbonInterface || ! $to instanceof CarbonInterface) {
            return $this->text('billing::invoice.payment_taken_back_no_period', [], $locale);
        }

        $books = new BooksZone($this->config);

        return $this->text('billing::invoice.payment_taken_back', [
            'from' => $books->dayOf($from)->settings(['locale' => $locale])->isoFormat('L'),
            'to' => $books->dayOf($to)->settings(['locale' => $locale])->isoFormat('L'),
        ], $locale);
    }

    /** The describer of a line: the class the line names, or the bound resolver where it names none. */
    private function describerOf(SubscriptionItem $item, CycleAmountResolver $amounts): ?CycleLineDescriber
    {
        $named = $item->preprocessor;

        if ($named === null || $named === '') {
            return $amounts instanceof CycleLineDescriber ? $amounts : null;
        }

        // A fixed line is priced without its preprocessor, so the column may hold any name. Only one that can answer is
        // built, a bound name or a class that describes lines: building another fails a cycle that never needed it.
        $describer = $this->container->bound($named) || is_a($named, CycleLineDescriber::class, true) ? $this->container->make($named) : null;

        return $describer instanceof CycleLineDescriber ? $describer : null;
    }

    /** The name the catalog gives a key, or null where none knows it. */
    private function labelOf(string $key, ?string $tier): ?string
    {
        $identity = $this->tiers->find($key);

        if ($identity instanceof TierIdentity) {
            return $identity->label;
        }

        if ($this->addons->exists($key)) {
            return $this->addons->label($key);
        }

        $tiers = $this->config->get('billing.tiers');

        foreach ([$tier, ...array_keys(is_array($tiers) ? $tiers : [])] as $candidate) {
            // One meter is read rather than all of a tier's, so a definition of another meter that cannot be read
            // does not stop a cycle over the name of this line.
            $meter = $candidate === null ? null : $this->meters->component((string) $candidate, $key);

            if ($meter instanceof MeteredComponent) {
                return $meter->label;
            }
        }

        return null;
    }

    /** @param  array<string, string|int>  $replace */
    private function text(string $key, array $replace, string $locale): string
    {
        return $this->fitted((string) Lang::get($key, $replace, $locale));
    }

    /** @param  array<string, string|int>  $replace */
    private function counted(string $key, int $count, array $replace, string $locale): string
    {
        return $this->fitted(Lang::choice($key, $count, [...$replace, 'count' => $count], $locale));
    }

    /** A text cut to the width of the column. */
    private function fitted(string $text): string
    {
        return mb_substr($text, 0, self::LIMIT);
    }
}
