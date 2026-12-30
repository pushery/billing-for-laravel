<?php

declare(strict_types=1);

namespace Pushery\Billing\Invoicing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Config\Repository;
use Pushery\Billing\Exceptions\InvalidBillingConfig;

/**
 * The calendar the books are kept in, `billing.invoices.timezone`: the days a document states are counted in it.
 *
 * The package keeps its moments in UTC. Books kept in another zone count their days there, so a period that begins at
 * midnight in Berlin begins on the day it has in Berlin, although that moment is still the day before in UTC. Where no
 * zone is configured, the days are counted in UTC.
 *
 * @internal
 */
final readonly class BooksZone
{
    public function __construct(private Repository $config) {}

    /** The day a moment falls on in the books, as the date a document states: that day at midnight. */
    public function dayOf(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::instance($moment)->setTimezone($this->name())->toDateString());
    }

    /** The first moment of a day in the books. The day is the one the value names as written, in its own zone. */
    public function midnightOf(DateTimeInterface $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day->format('Y-m-d'), $this->name());
    }

    /**
     * The configured zone, or UTC where none is named.
     *
     * A value that names no zone is refused. Read as UTC instead, it would date documents a day early or late without
     * a word.
     */
    private function name(): string
    {
        $zone = $this->config->get('billing.invoices.timezone');

        if ($zone === null || $zone === '') {
            return 'UTC';
        }

        if (! is_string($zone) || ! in_array($zone, DateTimeZone::listIdentifiers(), true)) {
            $named = is_string($zone) ? "'{$zone}'" : (string) json_encode($zone);

            throw InvalidBillingConfig::forKey('billing.invoices.timezone', "is {$named}, which is not a time zone identifier such as 'Europe/Berlin'");
        }

        return $zone;
    }
}
