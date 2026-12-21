<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Stripe;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Pushery\Billing\ValueObjects\PaymentAccount;
use Pushery\Billing\ValueObjects\WalletDomain;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentMethodDomain;

/**
 * Registers a shop's domain with the Stripe account of its merchant, for Apple Pay, Google Pay, Link and PayPal on the
 * shop's own page.
 *
 * The merchant's own key registers it, so the domain belongs to the merchant's account. Stripe answers per wallet
 * whether the domain is active there, and checks a registered domain again when asked.
 */
final readonly class StripePaymentMethodDomains
{
    public function __construct(
        private Repository $config,
    ) {}

    /**
     * Register a domain with the account, or find it where the account has it already.
     *
     * @param  string  $domain  the host name, such as `shop.example`, without a scheme or a path
     *
     * @throws InvalidArgumentException when the domain is no host name
     * @throws ApiErrorException when Stripe refuses the request or does not answer
     */
    public function register(PaymentAccount $account, string $domain): WalletDomain
    {
        $domain = $this->hostName($domain);
        $stripe = $this->client($account);

        return $this->walletDomain(
            $this->registered($stripe, $domain) ?? $stripe->paymentMethodDomains->create(['domain_name' => $domain]),
            $domain,
        );
    }

    /**
     * Have Stripe check a registered domain again, once the steps a wallet asks for are done, such as Apple Pay's
     * verification file on the domain.
     *
     * Stripe checks a domain as it registers it, and a wallet stays inactive there while one of its steps is missing. A
     * domain the account does not have yet is registered, which checks it as well.
     *
     * @param  string  $domain  the host name, such as `shop.example`, without a scheme or a path
     *
     * @throws InvalidArgumentException when the domain is no host name
     * @throws ApiErrorException when Stripe refuses the request or does not answer
     */
    public function validate(PaymentAccount $account, string $domain): WalletDomain
    {
        $domain = $this->hostName($domain);
        $stripe = $this->client($account);
        $registered = $this->registered($stripe, $domain);

        return $this->walletDomain(
            $registered instanceof PaymentMethodDomain
                ? $stripe->paymentMethodDomains->validate($registered->id)
                : $stripe->paymentMethodDomains->create(['domain_name' => $domain]),
            $domain,
        );
    }

    /**
     * @throws InvalidArgumentException when the domain is no host name
     */
    private function hostName(string $domain): string
    {
        $domain = strtolower(trim($domain));

        if (preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $domain) !== 1) {
            throw new InvalidArgumentException("A wallet domain is a host name such as `shop.example`, without a scheme or a path, and `{$domain}` is not.");
        }

        return $domain;
    }

    private function client(PaymentAccount $account): TimedStripeClient
    {
        $version = $this->config->get('billing.stripe.api_version');

        return StripeAccountClient::for($account, is_string($version) && $version !== '' ? $version : StripeServiceProvider::STRIPE_API_VERSION);
    }

    /**
     * The domain as the account has it registered, or null where the account does not have it.
     *
     * @throws ApiErrorException when Stripe refuses the request or does not answer
     */
    private function registered(TimedStripeClient $stripe, string $domain): ?PaymentMethodDomain
    {
        return $stripe->paymentMethodDomains->all(['domain_name' => $domain, 'limit' => 1])->data[0] ?? null;
    }

    private function walletDomain(PaymentMethodDomain $registered, string $domain): WalletDomain
    {
        $read = $registered->toArray();
        $wallets = [];

        foreach ($read as $wallet => $setting) {
            if (is_string($wallet) && is_array($setting) && is_string($setting['status'] ?? null)) {
                $wallets[$wallet] = $setting['status'] === 'active';
            }
        }

        return new WalletDomain(
            is_string($read['domain_name'] ?? null) ? $read['domain_name'] : $domain,
            ($read['enabled'] ?? false) === true,
            $wallets,
        );
    }
}
