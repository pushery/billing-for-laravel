<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Pushery\Billing\ValueObjects\Money;

/**
 * A return of money from the cash balance of a customer of a payment account to the customer's bank changed, as the
 * provider reported it on the account's webhook address. The application starts such a return with
 * `StripeAccountCustomers::refundBalance()`, which answers with the refund's id, and each change reports where that
 * refund stands now.
 *
 * `status` is the provider's name for where the refund stands: `requires_action` while the provider waits for the
 * customer's bank details, which it asks for by email, and again when the customer's bank sent the money back;
 * `pending` once the details are in; `succeeded` once the money went out to the customer's bank; `failed` when the
 * customer sent no details within 45 days; `canceled` when the refund was canceled before the details came. It stays
 * text, because the provider can add states. A refund that fails or is canceled leaves the money on the customer's
 * balance.
 */
final readonly class AccountCustomerBalanceRefundChanged implements BillingDomainEvent
{
    /**
     * @param  string  $provider  the account's provider, `stripe`
     * @param  string  $account  the account's key, as the application named it
     * @param  string  $customer  the provider's id of the customer whose balance the money comes from
     * @param  string  $refund  the provider's id of the refund, as the start of the return answered it
     * @param  string  $status  the provider's name for where the refund stands
     * @param  Money  $amount  what the refund returns
     * @param  ?string  $failureReason  why the provider gave the refund up, where it names a reason
     * @param  array<string, string|int>  $metadata  the values the application gave the refund when it started it
     * @param  bool  $testmode  whether the refund ran in the provider's test mode
     */
    public function __construct(
        public string $provider,
        public string $account,
        public string $customer,
        public string $refund,
        public string $status,
        public Money $amount,
        public ?string $failureReason,
        public array $metadata,
        public bool $testmode,
    ) {}
}
