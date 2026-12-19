<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * The relationship with a merchant has ended and cannot be resumed from the platform's side.
 *
 * Distinct from suspension because of what it says about money already sent: a suspended merchant can still
 * be reached for a reversal, a terminated one cannot. Anybody holding a claim against them — a chargeback
 * to recover, a negative balance to recoup — has to learn about this transition specifically, because it is
 * the moment their claim stopped being collectible.
 *
 * Raised inside a transaction, it reaches its listeners when that transaction commits, the outermost one
 * included: a listener reads what has been written, and a run that rolls back raises nothing.
 */
final readonly class MerchantTerminated implements BillingDomainEvent, ShouldDispatchAfterCommit
{
    public function __construct(
        public string $provider,
        public string $accountReference,
        public string $reason,
    ) {}
}
