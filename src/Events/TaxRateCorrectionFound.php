<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Pushery\Billing\Tax\TaxRateCorrection;

/**
 * An invoiced period is taxed at another rate than the one of its last day, and this is the first time it was found
 * at that rate.
 *
 * Dispatched once per invoice and rate of the last day: a second run over the same rate history dispatches nothing,
 * and a rate the history learns later for that day dispatches again. The correction names the invoice and its owner,
 * the period and its country, the net, the tax charged at the invoice's rate and the tax at the rate of the last day.
 * The invoice stays as it was issued; the difference belongs in the return of the day the period was carried out.
 */
final readonly class TaxRateCorrectionFound
{
    public function __construct(
        public TaxRateCorrection $correction,
    ) {}
}
