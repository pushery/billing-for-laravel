<?php

declare(strict_types=1);

namespace Pushery\Billing\Webhooks\Effects;

use Pushery\Billing\Contracts\DedupesOnReference;
use Pushery\Billing\Events\BillingDomainEvent;
use Pushery\Billing\Events\ChargebackReversed;
use Pushery\Billing\Support\BillingManager;
use Pushery\Billing\Support\LocalBillingEngine;
use RuntimeException;

/**
 * Takes back what {@see ReopenCycleOnChargeback} did, once the bank reverses the chargeback.
 *
 * The engine decides what the cycle and a charge of its own become ({@see LocalBillingEngine::chargebackReversed()});
 * this stays a lookup and a handoff. While an attempt on the cycle or the charge is in flight, its outcome decides what
 * there is to take back, so the effect fails and the queue tries it again. The next run of `billing:money-back:reconcile`
 * dispatches the reversal again for as long as this effect has not finished.
 *
 * Deduped on the chargeback, as the other effects of a reversal are: each reversed chargeback is its own claim.
 */
final readonly class RestoreCycleOnChargebackReversal implements DedupesOnReference
{
    public function __construct(private BillingManager $manager) {}

    public function __invoke(ChargebackReversed $event): void
    {
        $engine = $this->manager->driver()->engine();

        if (! $engine instanceof LocalBillingEngine) {
            return;
        }

        if (! $engine->chargebackReversed($event->reference, $event->amount, $event->disputeReference)) {
            throw new RuntimeException("The reversal of the chargeback {$event->disputeReference} waits for the attempt in flight on its order.");
        }
    }

    public function dedupReference(BillingDomainEvent $event): string
    {
        if (! $event instanceof ChargebackReversed) {
            throw new RuntimeException('RestoreCycleOnChargebackReversal only handles ChargebackReversed events.');
        }

        return 'reversed:'.$event->disputeReference;
    }
}
