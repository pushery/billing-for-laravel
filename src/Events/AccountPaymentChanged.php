<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Carbon\CarbonImmutable;
use Pushery\Billing\Enums\AccountPaymentStatus;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\PaymentChargeback;
use Pushery\Billing\ValueObjects\PaymentInstructions;
use Pushery\Billing\Webhooks\ReceivesTestPaymentsOfALiveAccount;

/**
 * A one-off payment into a payment account changed, as its provider reported it on the account's webhook address.
 *
 * It carries where the payment stood when the package read it, never a delta, and `observedAt` names that moment. A
 * queue can run a report after a newer one about the same payment: a listener that failed and runs again later, or a
 * replay. A listener that stores the latest state keeps the report with the later `observedAt` and drops the other.
 * Add-on, subscription and marketplace events are not raised for an account's payments, so nothing of the install
 * reads them as its own.
 */
final readonly class AccountPaymentChanged implements BillingDomainEvent
{
    /**
     * @param  string  $provider  the account's provider, such as `mollie`
     * @param  string  $account  the account's key, as the application named it
     * @param  string  $paymentReference  the provider's id of the payment, as the charge's result reported it
     * @param  Money  $amountRefunded  what went back to the customer so far, failed refunds not counted
     * @param  Money  $amountChargedBack  what the customer's bank took back and still holds
     * @param  ?string  $billingReference  the idempotency key the charge carried, such as the order's id
     * @param  array<string, string|int>  $metadata  the metadata the charge's options carried
     * @param  ?string  $refundReference  the provider's id of the refund that failed, with RefundFailed
     * @param  bool  $testmode  whether the payment ran in the provider's test mode, as the provider reports it: every
     *                          payment of a test account, and on a live account a payment made in test mode through
     *                          its OAuth access, such as a probe before the shop goes live, which
     *                          isTestPaymentOfALiveAccount() names
     * @param  list<PaymentChargeback>  $chargebacks  every chargeback of the payment with its time, reason and outcome,
     *                                                a reversed one included; `amountChargedBack` keeps counting only
     *                                                what the bank still holds
     * @param  CarbonImmutable  $observedAt  when the package worked out where the payment stands, so of two reports
     *                                       about the same payment the later one is the newer state
     * @param  ?string  $paymentMethod  the provider's id of the method the customer pays with, such as `banktransfer`
     *                                  at Mollie or `customer_balance` at Stripe, where the provider names it
     * @param  ?PaymentInstructions  $paymentInstructions  where an open bank transfer goes and the reference it
     *                                                     carries, while the transfer is still awaited
     * @param  ?string  $cardCountry  the country that issued the card the payment ran with, as two capitals of
     *                                ISO 3166-1 such as `NL`, where the provider names it: Stripe on the charge, Mollie
     *                                in the payment's details. Null for a payment without a card
     * @param  ?CarbonImmutable  $captureBefore  until when a reserved payment can be captured, in UTC, with
     *                                           `Authorized`: Mollie names it on the payment, Stripe on the card of
     *                                           the charge. Null for any other status and where the provider names
     *                                           no deadline
     * @param  ?bool  $accountTestmode  whether the account itself runs in the provider's test mode, as the
     *                                  application named it on its `PaymentAccount`. Null where whoever raised the
     *                                  event did not name it, and then the payment's own mode stands for it
     */
    public function __construct(
        public string $provider,
        public string $account,
        public string $paymentReference,
        public AccountPaymentStatus $status,
        public Money $amount,
        public Money $amountRefunded,
        public Money $amountChargedBack,
        public ?string $billingReference = null,
        public array $metadata = [],
        public ?string $refundReference = null,
        public bool $testmode = false,
        public array $chargebacks = [],
        public CarbonImmutable $observedAt = new CarbonImmutable,
        public ?string $paymentMethod = null,
        public ?PaymentInstructions $paymentInstructions = null,
        public ?string $cardCountry = null,
        public ?CarbonImmutable $captureBefore = null,
        public ?bool $accountTestmode = null,
    ) {}

    /**
     * Whether a live account made this payment in test mode, such as a probe through its OAuth access.
     *
     * No money moved, so the report never settles what a live charge owes. An effect receives it only where it
     * implements {@see ReceivesTestPaymentsOfALiveAccount}, and a listener of its own asks this before it follows the
     * report.
     */
    public function isTestPaymentOfALiveAccount(): bool
    {
        return $this->testmode && $this->accountTestmode === false;
    }
}
