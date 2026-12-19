<?php

declare(strict_types=1);

namespace Pushery\Billing\Tax;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Pushery\Billing\Events\TaxRateCorrectionFound;
use Pushery\Billing\Models\TaxRateCorrectionNotice;
use Pushery\Billing\Support\SweepAttempts;

/**
 * Announces each correction {@see TaxRateCorrections} names, once at the rate of its period's last day.
 *
 * A rate the dated history learns after a period was invoiced makes a correction without a row changing anywhere, so
 * nothing dispatches by itself. This reads the corrections and dispatches {@see TaxRateCorrectionFound} for each one
 * whose invoice was not announced at that rate before. The mark is the invoice and the rate of the last day: the same
 * rate stays quiet on every later run, and a rate the history learns later for that day is another correction.
 */
final readonly class TaxRateCorrectionSweep
{
    /** How many corrections one query reads the earlier announcements of. */
    private const int BATCH = 200;

    public function __construct(
        private TaxRateCorrections $corrections,
        private Dispatcher $events,
    ) {}

    /**
     * Announce every correction that was not announced at its rate before.
     *
     * @return int how many corrections were announced
     */
    public function announce(CarbonImmutable $now): int
    {
        $announced = 0;
        $attempts = new SweepAttempts;

        foreach (array_chunk($this->corrections->find()['corrections'], self::BATCH) as $batch) {
            $told = $this->announcedRates($batch);

            foreach ($batch as $correction) {
                if (in_array($correction->rateOfTheLastDayBps, $told[$correction->invoiceId] ?? [], true)) {
                    continue;
                }

                $sent = $attempts->attempt(function () use ($correction, $now): void {
                    $this->events->dispatch(new TaxRateCorrectionFound($correction));

                    // Marked after dispatching. A crash between the two announces once more, which somebody can live
                    // with; the other order loses the announcement, which is what this class exists to prevent.
                    TaxRateCorrectionNotice::model()::query()->create([
                        'invoice_id' => $correction->invoiceId,
                        'rate_bps' => $correction->rateOfTheLastDayBps,
                        'announced_at' => $now,
                    ]);
                });

                if ($sent) {
                    $announced++;
                }
            }
        }

        $attempts->finish();

        return $announced;
    }

    /**
     * The rates the invoices of a batch were announced at, by invoice.
     *
     * @param  list<TaxRateCorrection>  $batch
     * @return array<int, list<int>>
     */
    private function announcedRates(array $batch): array
    {
        $rates = [];
        $invoices = array_map(static fn (TaxRateCorrection $correction): int => $correction->invoiceId, $batch);

        foreach (TaxRateCorrectionNotice::model()::query()->whereIn('invoice_id', $invoices)->get(['invoice_id', 'rate_bps']) as $notice) {
            $rates[$notice->invoice_id][] = $notice->rate_bps;
        }

        return $rates;
    }
}
