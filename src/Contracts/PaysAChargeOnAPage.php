<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

use Illuminate\Database\Eloquent\Model;
use Pushery\Billing\Exceptions\ChargeNotPayableOnAPage;
use Pushery\Billing\Exceptions\EligibilityDenied;
use Pushery\Billing\ValueObjects\ClientIntent;

/**
 * A payment page for a charge on the mandate that is still open, on which the owner pays that same order.
 *
 * A charge on the mandate stays open where the owner has no mandate that can be charged off-session, or where the
 * provider refused it, and is otherwise collected after the owner's next paid cycle, or on the rungs of the dunning
 * ladder where no subscription of the owner runs. The page lets the owner pay it
 * now. Once the provider confirms the payment, the order {@see ChargesOnTheMandate::chargeOnTheMandate()} wrote is paid,
 * documented and announced as it is when the mandate pays it, and no second order is written. The payment also grants a
 * mandate, which becomes the owner's default where they have none.
 *
 * A contract of its own for the reason `ChargesOnTheMandate` is one. The Mollie driver binds it; on a Stripe install it
 * is not bound, so ask the container first.
 */
interface PaysAChargeOnAPage
{
    /**
     * Open a payment page for the owner's open charge under this reference, and hold the charge for it.
     *
     * While the page's payment is open, nothing else collects the charge: the owner's next paid cycle leaves it alone,
     * and a second page is refused. Once the provider reports that payment failed, canceled or expired, the charge is
     * open again, and the page opened before can no longer be paid.
     *
     * @param  string  $reference  the reference the charge was made under
     * @param  string  $returnUrl  where the owner comes back to from the page, paid or not
     * @return ClientIntent whose payload carries `checkout_url`, the page to send the owner to, and `payment_id`
     *
     * @throws EligibilityDenied where the owner may not transact
     * @throws ChargeNotPayableOnAPage where the owner has no charge under this reference, or it is not open
     */
    public function payOnAPage(Model $owner, string $reference, string $returnUrl): ClientIntent;
}
