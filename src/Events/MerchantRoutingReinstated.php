<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A suspended merchant may receive money again.
 *
 * Emitted only on a real transition. A provider that reports healthy capabilities every few minutes would
 * otherwise produce a stream of "reinstated" events for a merchant who was never suspended, and anything
 * downstream that notifies or unblocks on it would fire on each one.
 *
 * Raised inside a transaction, it reaches its listeners when that transaction commits, the outermost one
 * included: a listener reads what has been written, and a run that rolls back raises nothing.
 */
final readonly class MerchantRoutingReinstated implements BillingDomainEvent, ShouldDispatchAfterCommit
{
    public function __construct(
        public string $provider,
        public string $accountReference,
    ) {}
}
