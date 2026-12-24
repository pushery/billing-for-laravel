<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Stripe;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\PaymentAccount;
use Pushery\Billing\ValueObjects\PaymentAddress;
use Stripe\Exception\ApiErrorException;

/**
 * The customers of a Stripe payment account, for the payments that belong to one, and the money their balances hold.
 *
 * A bank transfer on Stripe's checkout page is paid into the balance of a customer of the account, and Stripe opens one
 * account for each customer's transfers. So the application creates the customer once per person who buys, keeps the
 * `cus_…` id, and names it as the `customerReference` of every charge of that person. The name and the email come from
 * the address, and an idempotency key makes a creation that is sent again return the customer the first one created.
 *
 * Money can stay on that balance: a transfer that arrives after its payment was canceled, the part of a payment that
 * had arrived when the payment was canceled, a refund of a payment made from the balance. Each movement of the balance
 * arrives as an `AccountCustomerBalanceChanged`, balance() reads what the balance holds, and refundBalance() returns
 * such money to the customer's bank.
 */
final readonly class StripeAccountCustomers
{
    public function __construct(private Repository $config) {}

    /**
     * A restricted key of the account creates a customer only with the right {@see StripeAccountRight::CustomersWrite},
     * which {@see StripeAccountSetup::missingRights()} asks for. An application that offers a bank transfer asks for it
     * when it connects the account; without it Stripe refuses the creation with a permission error.
     *
     * $reconciliation says how Stripe applies the money of a bank transfer that arrives on the customer's balance. A
     * customer created without it follows the default of the account, and on an account that leaves the money to the
     * merchant, a transfer pays for nothing until the merchant applies it in Stripe's dashboard.
     *
     * $locale names the customer's language as the application writes it, `de` or `de_AT`. Stripe writes its mails to the
     * customer in it, and without it in the default language the account has set for them. A locale that is no language
     * is left out.
     *
     * @param  array<string, string|int>  $metadata  values to keep with the customer, such as the shop and your own id
     * @return string the customer's id on the account, `cus_…`
     */
    public function create(PaymentAccount $account, ?PaymentAddress $address = null, array $metadata = [], ?string $idempotencyKey = null, ?StripeCashBalanceReconciliation $reconciliation = null, ?string $locale = null): string
    {
        $name = trim(implode(' ', array_filter([$address?->givenName, $address?->familyName], is_string(...))));
        $location = array_filter([
            'line1' => $address?->streetAndNumber,
            'line2' => $address?->streetAdditional,
            'postal_code' => $address?->postalCode,
            'city' => $address?->city,
            'state' => $address?->region,
            'country' => $address?->country,
        ], is_string(...));

        $params = array_filter([
            'name' => $name !== '' ? $name : $address?->organizationName,
            'email' => $address?->email,
            'phone' => $address?->phone,
            'address' => $location === [] ? null : $location,
            'preferred_locales' => StripeCustomerLocales::of([$locale]),
            'metadata' => $metadata === [] ? null : $metadata,
            'cash_balance' => $reconciliation instanceof StripeCashBalanceReconciliation ? ['settings' => ['reconciliation_mode' => $reconciliation->value]] : null,
        ], $this->isGiven(...));

        // @phpstan-ignore argument.type (the SDK's generated shape cannot express a payload assembled at run time)
        return $this->client($account)->customers->create($params, $idempotencyKey === null ? [] : ['idempotency_key' => $idempotencyKey])->id;
    }

    /**
     * Return money from the balance of a customer of the account to the customer's bank, and answer with the refund's
     * id, `rcb_…`, which every later report about it names.
     *
     * Stripe asks the customer for their bank details by email, at the address the customer carries on the account or
     * at $instructionsEmail, and waits 45 days for them. Without either address Stripe refuses the refund. Where the
     * refund stands arrives as an `AccountCustomerBalanceRefundChanged`. The balance reports the money leaving it as an
     * `AccountCustomerBalanceChanged` of type `return_initiated`, and coming back as `return_canceled` where the return
     * is canceled. The refund is one of the account's refunds, so a restricted key needs
     * {@see StripeAccountRight::RefundsWrite} for it, and the movements of the balance arrive with the account's
     * webhooks, which need no right of their own.
     *
     * @param  Money  $amount  what goes back, at most what the balance holds in that currency
     * @param  array<string, string|int>  $metadata  values to keep with the refund, which each report about it carries
     * @return string the refund's id on the account, `rcb_…`
     *
     * @throws InvalidArgumentException when $customer is empty or $amount is not above zero, before anything reaches Stripe
     * @throws ApiErrorException when Stripe refuses the refund, such as for a customer it has no address to write to
     */
    public function refundBalance(PaymentAccount $account, string $customer, Money $amount, ?string $instructionsEmail = null, array $metadata = [], ?string $idempotencyKey = null): string
    {
        if (trim($customer) === '' || ! $amount->isPositive()) {
            throw new InvalidArgumentException("A refund of a customer's balance needs the customer's id and an amount above zero.");
        }

        $params = array_filter([
            'amount' => StripeAmount::of($amount),
            'currency' => strtolower($amount->currency),
            'customer' => $customer,
            'origin' => 'customer_balance',
            'instructions_email' => $instructionsEmail,
            'metadata' => $metadata === [] ? null : $metadata,
        ], $this->isGiven(...));

        // @phpstan-ignore argument.type (the SDK's generated shape cannot express a payload assembled at run time)
        return $this->client($account)->refunds->create($params, $idempotencyKey === null ? [] : ['idempotency_key' => $idempotencyKey])->id;
    }

    /**
     * What the balance of a customer of the account holds: one amount for each currency that holds money, ordered by
     * currency code, and an empty list where it holds none.
     *
     * Money that arrived while a payment was open and that Stripe never applied to it, as on a customer whose money
     * the merchant applies by hand, is still on the balance after the payment is canceled, and no movement of the
     * balance names it again. Reading the balance after a cancellation finds it, and refundBalance() returns it. A
     * restricted key reads the balance only with the right {@see StripeAccountRight::CustomersRead}.
     *
     * @return list<Money>
     *
     * @throws InvalidArgumentException when $customer is empty, before anything reaches Stripe
     * @throws ApiErrorException when Stripe refuses the read, such as for a customer the account does not have
     */
    public function balance(PaymentAccount $account, string $customer): array
    {
        if (trim($customer) === '') {
            throw new InvalidArgumentException("Reading a customer's balance needs the customer's id.");
        }

        $available = $this->client($account)->customers->retrieveCashBalance($customer)->available?->toArray() ?? [];
        $held = [];

        foreach ($available as $currency => $amount) {
            if (is_int($amount) && $amount > 0) {
                $held[] = StripeAmount::toMoney($amount, (string) $currency);
            }
        }

        usort($held, static fn (Money $a, Money $b): int => strcmp($a->currency, $b->currency));

        return $held;
    }

    private function client(PaymentAccount $account): TimedStripeClient
    {
        $version = $this->config->get('billing.stripe.api_version');

        return StripeAccountClient::for($account, is_string($version) && $version !== '' ? $version : StripeServiceProvider::STRIPE_API_VERSION);
    }

    /**
     * Whether a field goes to Stripe, which takes no null for it.
     *
     * @param  mixed  $value  a field of the request, a string, a number or a list of values
     */
    private function isGiven(mixed $value): bool
    {
        return $value !== null;
    }
}
