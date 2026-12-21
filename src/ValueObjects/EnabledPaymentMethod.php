<?php

declare(strict_types=1);

namespace Pushery\Billing\ValueObjects;

/**
 * One payment method a payment account has turned on, as its provider describes it.
 *
 * The id is the provider's own, `creditcard` at Mollie and `card` at Stripe, because a shop that runs two providers
 * activates and orders the methods of each.
 */
final readonly class EnabledPaymentMethod
{
    /**
     * @param  string  $id  the provider's id of the method, such as `ideal`
     * @param  string  $name  the name to show, in the requested language where the provider translates it
     * @param  ?string  $image  the address of the method's logo, the vector version where the provider has one
     * @param  ?Money  $minimumAmount  the smallest amount the method takes, where the provider states one
     * @param  ?Money  $maximumAmount  the largest amount the method takes, null without a limit or where none is stated
     * @param  list<PaymentMethodIssuer>  $issuers  the banks or brands a customer picks from, for the methods that have them
     * @param  bool  $consumerCredit  whether paying with the method is a credit to the consumer: installments, or a payment
     *                                a provider other than the shop lets the consumer make later
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $image = null,
        public ?Money $minimumAmount = null,
        public ?Money $maximumAmount = null,
        public array $issuers = [],
        public bool $consumerCredit = false,
    ) {}

    /**
     * Whether the method takes this amount: in the currency of each limit the provider states, and inside it.
     *
     * A limit that is not stated narrows nothing. Stripe states none, so every amount passes there, and Stripe applies
     * the limits of the method when it creates the payment.
     */
    public function takes(Money $amount): bool
    {
        $minimum = $this->minimumAmount;
        $maximum = $this->maximumAmount;

        return (! $minimum instanceof Money || ($minimum->currency === $amount->currency && $amount->greaterThanOrEqual($minimum)))
            && (! $maximum instanceof Money || ($maximum->currency === $amount->currency && $amount->lessThanOrEqual($maximum)));
    }
}
