<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;
use Pushery\Billing\Models\Order;

/**
 * A charge on the mandate was paid: by the mandate at once, by the owner's credit as a whole, or by a direct debit
 * that settled later.
 *
 * Dispatched once for each order, as it turns paid and its document is issued, however often the provider reports the
 * payment. A charge that is refused, or still in flight, raises nothing.
 *
 * Raised inside a transaction, it reaches its listeners when that transaction commits, the outermost one
 * included: a listener reads what has been written, and a run that rolls back raises nothing.
 */
final readonly class ChargeOnTheMandatePaid implements BillingDomainEvent, ShouldDispatchAfterCommit
{
    use SerializesModels;

    public function __construct(
        public Order $order,
        /** The reference the application charged the order under, without the owner the order's own reference adds. */
        public string $reference,
    ) {}
}
