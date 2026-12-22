<?php

declare(strict_types=1);

namespace Pushery\Billing\Webhooks;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Pushery\Billing\Contracts\WebhookEventMapper;
use Pushery\Billing\Contracts\WebhookVerifier;
use Pushery\Billing\Events\AccountPaymentChanged;
use Pushery\Billing\Exceptions\AccountWebhookUnreadable;

/**
 * The verifier and the mapper for the webhooks of one payment account.
 *
 * Built per account by the driver of its provider: the verifier checks against the account's webhook secret,
 * and a mapper that reads back from the provider does so with the account's own client.
 */
final readonly class AccountWebhooks
{
    public function __construct(
        public WebhookVerifier $verifier,
        public WebhookEventMapper $mapper,
    ) {}

    /**
     * Where a payment of the account stands now, read back from the provider by its reference, as its webhook would
     * report it: for a page the customer returns to, which wants the answer before the webhook arrives.
     *
     * The reference is the one the charge returned: a Mollie payment, or at Stripe the Checkout Session of a charge on
     * its checkout page or a payment intent. A payment that has no state to report yet, and a reference the provider
     * does not know, answer an empty list. An answer the package cannot read, such as an amount in another form or a
     * status of a Stripe payment the package does not know, throws, so it is not taken for a payment without news. At
     * Stripe the refusal carries its reason: a status the package does not know, with Stripe's word for it, or a field
     * it cannot read, with its name. Each call reads from the provider.
     *
     * @return list<AccountPaymentChanged>
     *
     * @throws AccountWebhookUnreadable where Stripe states the payment under a status the package does not know or in a way it cannot read
     * @throws InvalidArgumentException where the provider states an amount in another form, as Mollie can
     */
    public function read(string $paymentReference): array
    {
        $changes = [];

        foreach ($this->mapper->map(Request::create('/', 'POST', ['id' => $paymentReference])) as $event) {
            if ($event instanceof AccountPaymentChanged) {
                $changes[] = $event;
            }
        }

        return $changes;
    }
}
