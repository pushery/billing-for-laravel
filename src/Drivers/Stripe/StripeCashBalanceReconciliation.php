<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Stripe;

/**
 * How Stripe applies the money that arrives on the balance of a customer of a Stripe payment account, such as a bank
 * transfer the customer sent for a payment.
 *
 * A customer created without one follows the default of the account, which the merchant sets in Stripe's dashboard.
 */
enum StripeCashBalanceReconciliation: string
{
    /** Stripe applies the money to an open payment of the customer by itself. */
    case Automatic = 'automatic';

    /** The money stays on the balance until the merchant applies it to a payment in Stripe's dashboard. */
    case Manual = 'manual';
}
