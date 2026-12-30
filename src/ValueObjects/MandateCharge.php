<?php

declare(strict_types=1);

namespace Pushery\Billing\ValueObjects;

use Pushery\Billing\Contracts\ChargesOnTheMandate;
use Pushery\Billing\Models\Order;

/**
 * Where a charge on the mandate stands once the call returns ({@see ChargesOnTheMandate}).
 *
 * The order is null where the lines came to nothing, so nothing was written. Otherwise its status says the rest: paid,
 * processing while a bank debit waits to settle, or open. An open order waits for the day its notice of a direct debit
 * allows, for the commit of the transaction the call was made in, or, with a failure, for the owner's next paid cycle,
 * or for the rungs of the dunning ladder where no subscription of the owner runs.
 *
 * The failure is `no_usable_mandate` where the owner has no mandate that can be charged off-session,
 * `nobody_to_notify` where the notice of its direct debit has nobody to go to, the reason the provider gave where it
 * refused or `charge_refused` where it named none, and null otherwise.
 */
final readonly class MandateCharge
{
    public function __construct(
        public ?Order $order,
        public ?string $failure = null,
    ) {}
}
