<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;
use Pushery\Billing\Models\Order;

/**
 * A charge of its own stays open, and no run tries it again: a late fee, default interest, the rest of a period, a
 * payment taken back and collected again, or a charge on the mandate, whose owner no subscription pays any more, and
 * whose last rung on the dunning ladder has passed.
 *
 * Dispatched once when that ladder ends, with the first failure where the ladder has no rung. A direct debit announced for
 * the charge and still waiting for its day is drawn first, and the event follows where it fails too. A subscription the
 * owner takes up later collects the charge with its next paid cycle all the same, and a charge on the mandate can be paid
 * on a page. The package sends the owner no mail for it, so the application decides what to tell them.
 *
 * Raised inside a transaction, it reaches its listeners when that transaction commits, the outermost one
 * included: a listener reads what has been written, and a run that rolls back raises nothing.
 */
final readonly class ChargeLeftOpen implements BillingDomainEvent, ShouldDispatchAfterCommit
{
    use SerializesModels;

    public function __construct(
        public Order $order,
        /**
         * Why the last attempt failed: `no_usable_mandate`, `nobody_to_notify`, `claim_released`, what the provider said,
         * or `charge_refused` where it named no reason.
         */
        public string $reason,
    ) {}
}
