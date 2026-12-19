<?php

declare(strict_types=1);

namespace Pushery\Billing\PriceChanges;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Pushery\Billing\Enums\PriceChangeKind;
use Pushery\Billing\Support\KeyedConfig;
use Pushery\Billing\ValueObjects\Money;

/**
 * The price changes `billing.price_changes.changes` declares, each read against every rule it has to keep.
 *
 * A change that breaks a rule is refused as a whole and names every rule it breaks, before anything is announced: a notice
 * shorter than its kind needs, a tier the catalog does not price, a meter the tier does not have, a price that is not a
 * positive amount, a day that is not a day, a text with no English. A refused change is announced to nobody and changes no
 * price.
 *
 * Besides `plan` and `metered`, a change can be of a kind the application names itself, one whose notice
 * `billing.price_changes.notice_months` sets under that name. Such a change prices nothing: it names the tiers whose
 * subscriptions it reaches under `tiers`, and the application, which puts that price on its own lines, asks
 * {@see PriceChanges::holdsFrom()} for the day it holds from.
 */
final readonly class DeclaredPriceChanges
{
    public function __construct(private Repository $config) {}

    /**
     * The declared changes that break no rule.
     *
     * @return list<PriceChange>
     */
    public function all(): array
    {
        $changes = [];

        foreach ($this->declared() as $key => $declared) {
            $read = $this->read($declared, $key);

            if ($read instanceof PriceChange) {
                $changes[] = $read;
            }
        }

        return $changes;
    }

    /**
     * Every rule each refused change breaks, by the change's key.
     *
     * @return array<string, list<string>>
     */
    public function refusals(): array
    {
        $refusals = [];

        foreach ($this->declared() as $key => $declared) {
            $read = $this->read($declared, $key);

            if (is_array($read)) {
                $refusals[$key] = $read;
            }
        }

        return $refusals;
    }

    /** @return array<string, mixed> */
    private function declared(): array
    {
        $declared = $this->config->get('billing.price_changes.changes', []);
        $changes = [];

        foreach (is_array($declared) ? $declared : [] as $key => $change) {
            $changes[(string) $key] = $change;
        }

        return $changes;
    }

    /**
     * The change, or every rule it breaks.
     *
     * @param  mixed  $declared  a declared price change as the config holds it, which a host may have written as any type
     * @return PriceChange|list<string>
     */
    private function read(mixed $declared, string $key): PriceChange|array
    {
        $change = is_array($declared) ? $declared : [];
        $problems = [];

        // The kind's name as declared: plan, metered, or a name the application gives a kind of its own, whose notice
        // is set under that name and which is read as PriceChangeKind::Own.
        $name = is_string($change['kind'] ?? null) ? $change['kind'] : '';
        $notices = $this->config->get('billing.price_changes.notice_months');
        $kind = match ($name) {
            PriceChangeKind::Plan->value => PriceChangeKind::Plan,
            PriceChangeKind::Metered->value => PriceChangeKind::Metered,
            default => $name !== '' && is_array($notices) && array_key_exists($name, $notices) ? PriceChangeKind::Own : null,
        };

        if (! $kind instanceof PriceChangeKind) {
            $problems[] = 'kind must be one of: plan, metered, or a kind of your own whose notice billing.price_changes.notice_months sets';
        }

        $announceOn = $this->day($change['announce_on'] ?? null);
        $effectiveOn = $this->day($change['effective_on'] ?? null);

        if (! $announceOn instanceof CarbonImmutable) {
            $problems[] = 'announce_on must be a day, written as YYYY-MM-DD';
        }

        if (! $effectiveOn instanceof CarbonImmutable) {
            $problems[] = 'effective_on must be a day, written as YYYY-MM-DD';
        }

        $months = $kind instanceof PriceChangeKind ? KeyedConfig::setting($this->config, 'billing.price_changes.notice_months', $name) : null;

        if ($kind instanceof PriceChangeKind && (! is_int($months) || $months < 0)) {
            $problems[] = "billing.price_changes.notice_months.{$name} must be a number of months";
        }

        if ($announceOn instanceof CarbonImmutable && $effectiveOn instanceof CarbonImmutable && is_int($months) && $months >= 0) {
            $earliest = PriceChange::earliestAfter($announceOn, $months);

            if ($effectiveOn->lessThan($earliest)) {
                $problems[] = "effective_on {$effectiveOn->toDateString()} is earlier than {$months} full months of notice allow from "
                    ."announce_on {$announceOn->toDateString()}; the first day they allow is {$earliest->toDateString()}";
            }
        }

        // A change of a tier's base price names its prices by tier, a change of a meter's price by tier and meter, and a
        // change of the application's own kind no price but its tiers. A change of an unknown kind is read for the prices
        // it names as a change of a base price.
        $prices = $kind === PriceChangeKind::Plan || ($kind === null && array_key_exists('prices', $change)) ? $this->prices($change['prices'] ?? null, $problems) : [];
        $meterPrices = $kind === PriceChangeKind::Metered ? $this->meterPrices($change['prices'] ?? null, $problems) : [];
        $tiers = $kind === PriceChangeKind::Own ? $this->ownTiers($change, $name, $problems) : [];

        if ($kind instanceof PriceChangeKind && $kind !== PriceChangeKind::Own && array_key_exists('tiers', $change)) {
            $problems[] = "tiers is for a kind of your own; a change of kind {$name} reaches the tiers its prices name";
        }

        $texts = $this->texts($change['text'] ?? null, $problems);

        if ($problems !== [] || ! $kind instanceof PriceChangeKind || ! $announceOn instanceof CarbonImmutable || ! $effectiveOn instanceof CarbonImmutable || ! is_int($months)) {
            return array_map(static fn (string $problem): string => "billing.price_changes.changes.{$key}: {$problem}", $problems);
        }

        return new PriceChange($key, $kind, $announceOn, $effectiveOn, $months, $prices, $texts, $meterPrices, $tiers);
    }

    /**
     * The tiers whose subscriptions a change of the application's own kind reaches. Such a change names no price, because
     * the application puts it on its own lines, so it names its tiers instead.
     *
     * @param  array<array-key, mixed>  $change  the change as the config declares it
     * @param  list<string>  $problems
     *
     * @param-out  list<string>  $problems
     *
     * @return list<string>
     */
    private function ownTiers(array $change, string $kind, array &$problems): array
    {
        if (array_key_exists('prices', $change)) {
            $problems[] = "a change of kind {$kind} names no prices, because the application prices it itself";
        }

        $declared = $change['tiers'] ?? null;

        if (! is_array($declared) || $declared === []) {
            $problems[] = 'tiers must name at least one tier whose subscriptions the change reaches';

            return [];
        }

        $tiers = [];

        foreach ($declared as $tier) {
            if (! is_string($tier)) {
                $problems[] = 'tiers must name each tier by its key';

                continue;
            }

            if (! is_array(KeyedConfig::setting($this->config, 'billing.tiers', $tier))) {
                $problems[] = "tier '{$tier}' is not a tier of the catalog";

                continue;
            }

            $tiers[] = $tier;
        }

        return array_values(array_unique($tiers));
    }

    /**
     * The new price of each tier, in the currency the tier is priced in.
     *
     * @param  mixed  $declared  the change's prices as the config declares them, which a host may have written as any type
     * @param  list<string>  $problems
     *
     * @param-out  list<string>  $problems
     *
     * @return array<string, Money>
     */
    private function prices(mixed $declared, array &$problems): array
    {
        if (! is_array($declared) || $declared === []) {
            $problems[] = 'prices must name at least one tier';

            return [];
        }

        $prices = [];

        foreach ($declared as $tier => $minor) {
            $tier = (string) $tier;
            $current = KeyedConfig::setting($this->config, 'billing.tiers', $tier, 'price_display');
            $currency = is_array($current) && is_string($current['currency'] ?? null) ? $current['currency'] : null;

            if ($currency === null) {
                $problems[] = "tier '{$tier}' is not a tier the catalog gives a price";

                continue;
            }

            if (! is_int($minor) || $minor < 1) {
                $problems[] = "the price of tier '{$tier}' must be a positive amount in minor units";

                continue;
            }

            $prices[$tier] = Money::of($minor, $currency);
        }

        return $prices;
    }

    /**
     * The new price per package of each meter, by tier, in the currency the catalog prices the meter in.
     *
     * @param  mixed  $declared  the change's meter prices as the config declares them, which a host may have written as any type
     * @param  list<string>  $problems
     *
     * @param-out  list<string>  $problems
     *
     * @return array<string, array<string, Money>>
     */
    private function meterPrices(mixed $declared, array &$problems): array
    {
        if (! is_array($declared) || $declared === []) {
            $problems[] = 'prices must name at least one tier';

            return [];
        }

        $prices = [];

        foreach ($declared as $tier => $meters) {
            $tier = (string) $tier;
            $metered = KeyedConfig::setting($this->config, 'billing.tiers', $tier, 'metered');

            if (! is_array($meters) || $meters === []) {
                $problems[] = "the prices of tier '{$tier}' must name its meters, each with its price per package";

                continue;
            }

            foreach ($meters as $meter => $minor) {
                $meter = (string) $meter;
                $definition = is_array($metered) ? ($metered[$meter] ?? null) : null;
                $unitPrice = is_array($definition) ? ($definition['unit_price'] ?? null) : null;
                $currency = is_array($unitPrice) && is_string($unitPrice['currency'] ?? null) ? $unitPrice['currency'] : null;

                if ($currency === null) {
                    $problems[] = "tier '{$tier}' has no meter '{$meter}' the catalog gives a price per package";

                    continue;
                }

                if (! is_int($minor) || $minor < 1) {
                    $problems[] = "the price of meter '{$meter}' of tier '{$tier}' must be a positive amount in minor units";

                    continue;
                }

                $prices[$tier][$meter] = Money::of($minor, $currency);
            }
        }

        return $prices;
    }

    /**
     * What changes, by language.
     *
     * @param  mixed  $declared  the change's texts as the config declares them, which a host may have written as any type
     * @param  list<string>  $problems
     *
     * @param-out  list<string>  $problems
     *
     * @return array<string, string>
     */
    private function texts(mixed $declared, array &$problems): array
    {
        $texts = [];

        foreach (is_array($declared) ? $declared : [] as $language => $text) {
            if (is_string($text) && trim($text) !== '') {
                $texts[(string) $language] = $text;
            }
        }

        if (! isset($texts['en'])) {
            $problems[] = 'text must say what changes in English, under en';
        }

        return $texts;
    }

    /**
     * The day a value names, as midnight UTC, or null where it names none or one the calendar does not have.
     *
     * @param  mixed  $value  a day as the config declares it, which a host may have written as any type
     */
    private function day(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::create((int) $parts[1], (int) $parts[2], (int) $parts[3], 0, 0, 0, 'UTC');
    }
}
