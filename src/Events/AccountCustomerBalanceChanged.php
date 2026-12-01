<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Carbon\CarbonImmutable;
use Pushery\Billing\ValueObjects\Money;

/**
 * The cash balance of a customer of a payment account moved, as the provider reported it on the account's webhook
 * address. A partly funded bank transfer whose payment was canceled, a refund of a payment that was paid from the
 * balance, and a transfer that arrives after its payment was canceled all leave money there, and the money stays with
 * the provider until the account returns it to the customer's bank.
 *
 * `type` is the provider's name for the movement, such as `unapplied_from_payment`, `refunded_from_payment`, `funded`,
 * `return_initiated` or `return_canceled`. It stays text, because the provider adds kinds of movement.
 */
final readonly class AccountCustomerBalanceChanged implements BillingDomainEvent
{
    /**
     * @param  string  $provider  the account's provider, `stripe`
     * @param  string  $account  the account's key, as the application named it
     * @param  string  $customer  the provider's id of the customer whose balance moved
     * @param  string  $transaction  the provider's id of the movement
     * @param  string  $type  the provider's name for the movement
     * @param  Money  $netAmount  what the movement added to the balance, or, below zero, took from it
     * @param  Money  $endingBalance  what the balance holds in that currency after the movement
     * @param  ?string  $paymentReference  the payment the money came from or went to, where the provider names one
     * @param  ?string  $refundReference  the refund that put the money on the balance, where the provider names one
     * @param  bool  $testmode  whether the movement ran in the provider's test mode
     * @param  CarbonImmutable  $occurredAt  when the provider recorded the movement
     */
    public function __construct(
        public string $provider,
        public string $account,
        public string $customer,
        public string $transaction,
        public string $type,
        public Money $netAmount,
        public Money $endingBalance,
        public ?string $paymentReference,
        public ?string $refundReference,
        public bool $testmode,
        public CarbonImmutable $occurredAt,
    ) {}
}
