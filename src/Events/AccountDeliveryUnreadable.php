<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Pushery\Billing\Enums\UnreadableReason;

/**
 * A delivery to the webhook address of a payment account stated something the package cannot read, so the receiver
 * left it unhandled and answered with an error, and the provider delivers it again. Dispatched before the receiver
 * answers, for each such delivery and each redelivery of it.
 *
 * At Stripe that is a payment, a dispute or a movement of a customer's balance whose status the package does not know,
 * or in which a field the package reads is missing or has another form. The reason tells the two apart, with the
 * provider's word for the status or the name of the field.
 */
final readonly class AccountDeliveryUnreadable
{
    /**
     * @param  string  $provider  the account's provider, `stripe`
     * @param  string  $account  the account's key, as the application named it
     * @param  string  $delivery  the key the delivery is recorded under, the provider's id of the event
     * @param  ?string  $paymentReference  the provider's id of the payment the delivery is about, where it names one
     * @param  ?string  $paymentAlias  the other id the payment goes by, or the reference itself where it goes by one
     * @param  UnreadableReason  $reason  whether the status is unknown or a field cannot be read
     * @param  ?string  $status  the provider's word for a status the package does not know, null for a field
     * @param  ?string  $field  the field the package cannot read, as the provider names it, null for a status
     */
    public function __construct(
        public string $provider,
        public string $account,
        public string $delivery,
        public ?string $paymentReference,
        public ?string $paymentAlias,
        public UnreadableReason $reason,
        public ?string $status,
        public ?string $field,
    ) {}
}
