<?php

declare(strict_types=1);

namespace Pushery\Billing\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Pushery\Billing\Events\TaxRateCorrectionFound;
use Pushery\Billing\Tax\TaxRateCorrections;
use Pushery\Billing\Tax\TaxRateCorrectionSweep;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Announce each invoiced period that a change of rate leaves taxed at another rate than the one of its last day.
 *
 * Meant to run daily, and the package schedules it. A rate the dated history learns after a period was invoiced makes a
 * correction that no row records, so an application hears of it here, through {@see TaxRateCorrectionFound}, once per
 * invoice and rate of the last day. Run it right after the history learned a rate to hear of the corrections the same
 * hour. It writes nothing to an invoice: the correction belongs in the return of the day the period was carried out.
 */
#[AsCommand(name: 'billing:tax-rates:announce-corrections')]
final class AnnounceTaxRateCorrectionsCommand extends Command
{
    protected $signature = 'billing:tax-rates:announce-corrections';

    protected $description = 'Announce each tax rate correction once at the rate of its period\'s last day, through TaxRateCorrectionFound';

    public function handle(TaxRateCorrections $corrections, TaxRateCorrectionSweep $sweep): int
    {
        if (! $corrections->haveAHistory()) {
            $this->components->info('No dated rate history is configured (billing.tax_matrix.history) or bound (ProvidesTaxRateHistory), so no rate has changed under an invoiced period.');

            return self::SUCCESS;
        }

        $announced = $sweep->announce(CarbonImmutable::now());

        $this->components->info(OutputFormatter::escape($announced === 0
            ? 'No tax rate correction was found that was not announced at its rate before.'
            : "Announced {$announced} tax rate correction(s)."));

        return self::SUCCESS;
    }
}
