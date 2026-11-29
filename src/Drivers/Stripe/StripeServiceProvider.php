<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Stripe;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Pushery\Billing\Contracts\AdoptsCollectedPaymentMethod;
use Pushery\Billing\Contracts\ArrangesAnnualTerms;
use Pushery\Billing\Contracts\AttachesVerifiedVatIds;
use Pushery\Billing\Contracts\CardPresentPayments;
use Pushery\Billing\Contracts\Checkout;
use Pushery\Billing\Contracts\CreditSync;
use Pushery\Billing\Contracts\CustomerDirectory;
use Pushery\Billing\Contracts\CustomerRegistry;
use Pushery\Billing\Contracts\EnabledPaymentMethods;
use Pushery\Billing\Contracts\HostedPortal;
use Pushery\Billing\Contracts\Invoices;
use Pushery\Billing\Contracts\LateFees;
use Pushery\Billing\Contracts\MarketplaceWebhookEventMapper;
use Pushery\Billing\Contracts\MarketplaceWebhookVerifier;
use Pushery\Billing\Contracts\MerchantCouponProvisioner;
use Pushery\Billing\Contracts\MerchantOnboarding;
use Pushery\Billing\Contracts\MerchantPriceProvisioner;
use Pushery\Billing\Contracts\MeterInspector;
use Pushery\Billing\Contracts\MirrorsCardOnFile;
use Pushery\Billing\Contracts\MovesMerchantShare;
use Pushery\Billing\Contracts\OneTimeCharge;
use Pushery\Billing\Contracts\PairsReadersByTheirCode;
use Pushery\Billing\Contracts\PaymentCsp;
use Pushery\Billing\Contracts\PaymentMethods;
use Pushery\Billing\Contracts\PaysOutstandingInvoices;
use Pushery\Billing\Contracts\PreviewsSwaps;
use Pushery\Billing\Contracts\ProrationStrategy;
use Pushery\Billing\Contracts\ReadsProviderComputedTax;
use Pushery\Billing\Contracts\ReadsRoutedInvoiceCommission;
use Pushery\Billing\Contracts\ReadsSubscriptionPayments;
use Pushery\Billing\Contracts\ReportsMovedShares;
use Pushery\Billing\Contracts\SeatBilling;
use Pushery\Billing\Contracts\StartsSubscriptions;
use Pushery\Billing\Contracts\SubmitsDisputeEvidence;
use Pushery\Billing\Contracts\SubscriptionActions;
use Pushery\Billing\Contracts\SubscriptionSync;
use Pushery\Billing\Contracts\SupplyRegimeResolver;
use Pushery\Billing\Contracts\TakesCycleCommissionOnNet;
use Pushery\Billing\Contracts\UpcomingInvoice;
use Pushery\Billing\Contracts\UsageReporter;
use Pushery\Billing\Contracts\WebhookEventMapper;
use Pushery\Billing\Contracts\WebhookVerifier;
use Pushery\Billing\Drivers\NullBillingEngine;
use Pushery\Billing\Drivers\NullCustomerRegistry;
use Pushery\Billing\Events\AddonPurchased;
use Pushery\Billing\Events\AddonRefunded;
use Pushery\Billing\Events\ChargebackReceived;
use Pushery\Billing\Events\ChargebackReversed;
use Pushery\Billing\Events\CustomerDeleted;
use Pushery\Billing\Events\DefaultPaymentMethodChanged;
use Pushery\Billing\Events\DisputeOpened;
use Pushery\Billing\Events\InPersonSaleCanceled;
use Pushery\Billing\Events\InPersonSalePaid;
use Pushery\Billing\Events\InvoiceCorrected;
use Pushery\Billing\Events\InvoiceFinalized;
use Pushery\Billing\Events\InvoiceUpcoming;
use Pushery\Billing\Events\MandateEstablished;
use Pushery\Billing\Events\MandateRevoked;
use Pushery\Billing\Events\MerchantAccountDeauthorized;
use Pushery\Billing\Events\MerchantAccountUpdated;
use Pushery\Billing\Events\MerchantPayoutFailed;
use Pushery\Billing\Events\MerchantTransferReversedByProvider;
use Pushery\Billing\Events\PaymentActionRequired;
use Pushery\Billing\Events\PaymentFailed;
use Pushery\Billing\Events\PaymentMethodCollected;
use Pushery\Billing\Events\PaymentSucceeded;
use Pushery\Billing\Events\RoutedChargeAbandoned;
use Pushery\Billing\Events\RoutedChargeConfirmed;
use Pushery\Billing\Events\RoutedSubscriptionInvoiceDrafted;
use Pushery\Billing\Events\RoutedSubscriptionInvoicePaid;
use Pushery\Billing\Events\SaleCountryReported;
use Pushery\Billing\Events\SubscriptionStateChanged;
use Pushery\Billing\Events\TaxIdVerificationReported;
use Pushery\Billing\Events\TrialEnding;
use Pushery\Billing\Support\BillingManager;
use Pushery\Billing\Support\RedirectPaymentCsp;
use Pushery\Billing\Support\WebhookSecretGuard;
use Pushery\Billing\ValueObjects\PaymentAccount;
use Pushery\Billing\Webhooks\AccountWebhooks;
use Pushery\Billing\Webhooks\Effects\AdoptCollectedPaymentMethod;
use Pushery\Billing\Webhooks\Effects\ArrangeMonthlyAfterAnnualTerm;
use Pushery\Billing\Webhooks\Effects\ClaimChargebackClawback;
use Pushery\Billing\Webhooks\Effects\CloseInPersonSale;
use Pushery\Billing\Webhooks\Effects\CorrectChainOnChargeback;
use Pushery\Billing\Webhooks\Effects\CreditAddonPurchase;
use Pushery\Billing\Webhooks\Effects\DebitCreditAppliedByProvider;
use Pushery\Billing\Webhooks\Effects\DocumentInPersonSale;
use Pushery\Billing\Webhooks\Effects\FlushUpcomingUsage;
use Pushery\Billing\Webhooks\Effects\ForgetDeletedCustomer;
use Pushery\Billing\Webhooks\Effects\GrantPurchasedContent;
use Pushery\Billing\Webhooks\Effects\InvoiceLocalPurchase;
use Pushery\Billing\Webhooks\Effects\IssueDocumentForRoutedHostedPurchase;
use Pushery\Billing\Webhooks\Effects\IssueLocalCreditNote;
use Pushery\Billing\Webhooks\Effects\MarkMerchantDeauthorized;
use Pushery\Billing\Webhooks\Effects\MirrorDefaultPaymentMethod;
use Pushery\Billing\Webhooks\Effects\PersistInvoice;
use Pushery\Billing\Webhooks\Effects\PersistInvoiceCorrection;
use Pushery\Billing\Webhooks\Effects\RecordFailedMerchantPayout;
use Pushery\Billing\Webhooks\Effects\RecordOpenedDispute;
use Pushery\Billing\Webhooks\Effects\RecordProviderFee;
use Pushery\Billing\Webhooks\Effects\RecordProviderTransferReversal;
use Pushery\Billing\Webhooks\Effects\RecordRoutedSubscriptionCharge;
use Pushery\Billing\Webhooks\Effects\RecordTaxIdVerification;
use Pushery\Billing\Webhooks\Effects\RecordTheDestinationOfARoutedSale;
use Pushery\Billing\Webhooks\Effects\RefreshMerchantCapabilities;
use Pushery\Billing\Webhooks\Effects\ReinstateLocalInvoiceOnChargebackReversal;
use Pushery\Billing\Webhooks\Effects\ReopenWriteOffOnLateReceipt;
use Pushery\Billing\Webhooks\Effects\RestoreAccessOnChargebackReversal;
use Pushery\Billing\Webhooks\Effects\RestoreAddonPurchaseOnChargebackReversal;
use Pushery\Billing\Webhooks\Effects\ReverseAddonPurchase;
use Pushery\Billing\Webhooks\Effects\ReverseSaleIntoClosedMarket;
use Pushery\Billing\Webhooks\Effects\RevokeAccessOnChargeback;
use Pushery\Billing\Webhooks\Effects\RevokeAccessOnRefund;
use Pushery\Billing\Webhooks\Effects\RevokeMandate;
use Pushery\Billing\Webhooks\Effects\SendContractConfirmation;
use Pushery\Billing\Webhooks\Effects\SendDunningNotice;
use Pushery\Billing\Webhooks\Effects\SendPaymentActionRequiredNotice;
use Pushery\Billing\Webhooks\Effects\SendPaymentReceipt;
use Pushery\Billing\Webhooks\Effects\SendPurchaseConfirmation;
use Pushery\Billing\Webhooks\Effects\SendSubscriptionActivatedNotice;
use Pushery\Billing\Webhooks\Effects\SendSubscriptionCanceledNotice;
use Pushery\Billing\Webhooks\Effects\SendTrialEndingNotice;
use Pushery\Billing\Webhooks\Effects\SettleRoutedChargeOnConfirmation;
use Pushery\Billing\Webhooks\Effects\StoreMandate;
use Pushery\Billing\Webhooks\Effects\SyncPlanFromSubscription;
use Pushery\Billing\Webhooks\Effects\TakeHostedPurchaseCommissionOnNet;
use Pushery\Billing\Webhooks\Effects\TakeRoutedCycleCommissionOnNet;
use Pushery\Billing\Webhooks\WebhookEffectRegistry;
use Stripe\StripeClient;

/**
 * Wires the Stripe driver into the container: a configured Stripe SDK client, the driver factory the
 * BillingManager resolves for the "stripe" name, and the concrete implementations of the neutral
 * account-hub and webhook contracts. Registered by the package's service provider; the future
 * Local-engine drivers ship their own providers that rebind these when they are the active driver.
 */
final class StripeServiceProvider extends ServiceProvider
{
    /**
     * The Stripe API version the package is written and tested against. The default a consuming app runs
     * on unless it sets billing.stripe.api_version. Moving this is a deliberate act, never a side effect of a
     * dependency update: read Stripe's changelog for the new version for removed or renamed fields on the
     * objects the webhook mappers read, bump it, run the live-Stripe suite against the new version, point
     * each webhook endpoint at it and let `billing:doctor` confirm, and ship.
     *
     * ## Why it must equal Cashier's
     *
     * Cashier builds its own client with `Cashier::STRIPE_VERSION`, which is `StripeApiVersion::CURRENT`
     * — the SDK's constant. So Cashier's version moves with every SDK update while this one, correctly,
     * does not. Apart, the two talk to the same Stripe account about the same objects in two different
     * response shapes. The rule above guards the half that does not move on its own, and both values are
     * held equal before a release, so a drift fails there instead of waiting to be noticed.
     *
     * Matching Cashier's value is an alignment, not a departure. It is also the floor the Accounts v2 API
     * requires: under `basil` that API is not addressable at all on the real test API.
     */
    public const string STRIPE_API_VERSION = '2026-08-26.dahlia';

    #[Override]
    public function register(): void
    {
        // The seam the routed-cycle effect reads its commission through. Bound in the driver provider, so
        // an install on another driver never resolves a Stripe client for it -- and the effect itself never
        // learns whose API answered.
        $this->app->bind(ReadsRoutedInvoiceCommission::class, fn (Application $app): StripeRoutedInvoiceCommission => new StripeRoutedInvoiceCommission($app->make(StripeClient::class)));

        // The second seam of the same shape, and for the same reason: the hosted-purchase effect needs the
        // rate a provider applied, which lives on the sale's line items rather than in its completion event.
        $this->app->bind(ReadsProviderComputedTax::class, fn (Application $app): StripeCheckoutSessionTax => new StripeCheckoutSessionTax($app->make(StripeClient::class)));

        // And the seam that sets a drafted cycle's commission on the net, bound here for the same reason as the reader.
        $this->app->bind(TakesCycleCommissionOnNet::class, fn (Application $app): StripeCycleCommissionOnNet => new StripeCycleCommissionOnNet($app->make(StripeClient::class)));

        $this->app->bind(StripeClient::class, fn (Application $app): StripeClient => new StripeClient([
            'api_key' => $this->apiKey($app),
            'stripe_version' => $this->apiVersion($app),
        ]));

        $this->app->bind(CustomerDirectory::class, StripeCustomerDirectory::class);
        $this->app->bind(HostedPortal::class, StripeHostedPortal::class);
        $this->app->bind(PaymentMethods::class, StripePaymentMethods::class);
        // A card added on the hosted page becomes the one the next charge reads. Bound here only: the seam
        // exists because this provider's setup session attaches a method and sets nothing.
        $this->app->bind(AdoptsCollectedPaymentMethod::class, StripePaymentMethods::class);
        // The engine keeps a copy of the default card on the owner, in Cashier's columns, and this is what writes it.
        $this->app->bind(MirrorsCardOnFile::class, StripePaymentMethods::class);
        // Answering a dispute is a capability of the provider, not of every driver: Mollie takes no evidence
        // through its API, so the Mollie provider takes this binding out again and a host can ask the container
        // whether the step exists.
        $this->app->bind(SubmitsDisputeEvidence::class, StripeDisputeEvidence::class);
        // A proven VAT number on the customer is what a checkout reverse-charges on. A capability of the same kind,
        // taken out again by the Mollie provider, whose customers carry no tax ids.
        $this->app->bind(AttachesVerifiedVatIds::class, StripeVerifiedVatIds::class);
        // Payment in person is a capability of the same kind: a driver binds it when its provider runs card readers,
        // and a host asks the container before it offers a counter sale. The Mollie provider rebinds it to its own
        // terminals when Mollie is the driver. Pairing is bound on its own, because Stripe pairs by the code the
        // reader shows and Mollie the other way round.
        $this->app->bind(CardPresentPayments::class, StripeCardPresentPayments::class);
        $this->app->bind(PairsReadersByTheirCode::class, StripeCardPresentPayments::class);
        $this->app->bind(Invoices::class, StripeInvoices::class);
        $this->app->bind(UpcomingInvoice::class, StripeUpcomingInvoice::class);
        $this->app->bind(SubscriptionActions::class, StripeSubscriptionActions::class);
        // What a swap would cost, priced by Stripe for the change the swap makes. Bound on its own rather than read off
        // `SubscriptionActions`, whose binding a balance wraps; the Mollie and the Shopify provider take it out again.
        $this->app->bind(PreviewsSwaps::class, StripeSubscriptionActions::class);
        // A consumer's annual subscription goes on monthly once its year ends, arranged at Stripe before the year ends.
        $this->app->bind(ArrangesAnnualTerms::class, StripeAnnualTerms::class);
        // Paying the open invoice at the owner's request is a capability of the same kind as the reader path: the
        // Mollie and the Shopify provider take it out again, and a host asks the container before it offers it.
        $this->app->bind(PaysOutstandingInvoices::class, StripeOutstandingInvoices::class);
        // The payment behind a subscription's period in progress, which a withdrawal refunds against.
        $this->app->bind(ReadsSubscriptionPayments::class, StripeSubscriptionPayments::class);
        $this->app->bind(OneTimeCharge::class, StripeOneTimeCharge::class);
        $this->app->bind(Checkout::class, StripeCheckout::class);
        // The screen's own question -- start a subscription -- answered in this driver's shape. Bound
        // beside `Checkout` rather than instead of it: the hosted checkout is still what performs the act,
        // and a consumer calling it directly keeps working.
        $this->app->bind(StartsSubscriptions::class, StripeSubscriptionStarter::class);
        $this->app->bind(SubscriptionSync::class, StripeSubscriptionSync::class);

        // The receiving side. Bound whenever the Stripe driver is active, not only with the marketplace
        // switched on: onboarding merchants and gating them comes before the switch in the go-live order,
        // so a binding that appeared only once the switch was on would be missing exactly when it is used.
        $this->app->bind(MerchantOnboarding::class, StripeMerchantOnboarding::class);

        // The second half of a separate-transfer sale. Bound here rather than in the neutral provider,
        // because moving a share is a provider operation and the neutral layer must not know how.
        $this->app->bind(MovesMerchantShare::class, StripeMerchantTransfers::class);
        // Reading a transfer back is bound separately from moving one, because they are different
        // privileges and a driver may honestly have one without the other — a provider that routes the
        // share as part of the payment makes no transfer and has nothing to audit.
        $this->app->bind(ReportsMovedShares::class, StripeMerchantTransfers::class);
        // A merchant's tier price is minted on the platform account under every posture. A price has to live
        // on the account the checkout session runs on, and every session this package opens runs there: both
        // charge types it offers are platform charges, and the provider requires the price of a destination
        // charge to be defined on the platform. The posture decides who the buyer transacts with and which
        // documents exist, not which account holds a provider object.
        //
        // StripeMerchantPriceProvisioner remains for an application that runs direct charges on the merchant's
        // own account; such an application binds it itself.
        $this->app->bind(MerchantPriceProvisioner::class, StripePlatformPriceProvisioner::class);
        // The coupon follows the price: it has to exist on the account its session runs on, which is the
        // platform account for every session this package opens.
        $this->app->bind(MerchantCouponProvisioner::class, StripePlatformCouponProvisioner::class);
        $this->app->bind(MarketplaceWebhookVerifier::class, StripeMarketplaceWebhookVerifier::class);
        $this->app->bind(MarketplaceWebhookEventMapper::class, StripeMarketplaceWebhookEventMapper::class);
        // Stripe books proration on its own side, but the account hub still previews the cost of a
        // swap before committing — the Stripe strategy does that via create_preview. This replaces the
        // generic strategy the core provider bound a moment ago, which is what makes that one a real
        // default rather than a described one: the core binds first, every driver overrides after.
        $this->app->bind(ProrationStrategy::class, StripeProrationStrategy::class);
        $this->app->bind(WebhookVerifier::class, StripeWebhookVerifier::class);
        $this->app->bind(WebhookEventMapper::class, StripeWebhookEventMapper::class);
        $this->app->bind(PaymentCsp::class, StripePaymentCsp::class);
        $this->app->bind(SeatBilling::class, StripeSeatBilling::class);
        // Usage is billed by Stripe's own meters; the package hands it the units it recorded.
        $this->app->bind(UsageReporter::class, StripeUsageReporter::class);
        // billing:meters:check verifies the configured meters against Stripe's active meters.
        $this->app->bind(MeterInspector::class, StripeMeterInspector::class);
        // Dunning late fees ride on the next Stripe invoice as a pending invoice item.
        $this->app->bind(LateFees::class, StripeLateFees::class);
        // Package credit is mirrored onto the Stripe customer balance so it reduces the next invoice.
        $this->app->bind(CreditSync::class, StripeCreditSync::class);

        // Whether erasing an owner also deletes their customer at Stripe. Off unless the app asks: it is
        // irreversible, and it cancels that customer's live subscriptions at the provider.
        $this->app->bind(CustomerRegistry::class, function (Application $app): CustomerRegistry {
            $forget = $app->make(Repository::class)->get('billing.erasure.forget_customer', false);

            return (bool) $forget
                ? $app->make(StripeCustomerRegistry::class)
                : new NullCustomerRegistry;
        });
    }

    public function boot(): void
    {
        $this->app->make(BillingManager::class)->extend(
            'stripe',
            fn (): StripeDriver => new StripeDriver(
                new StripePaymentRails(
                    $this->app->make(StripeClient::class),
                    $this->app->make(Repository::class),
                    $this->app->make(SupplyRegimeResolver::class),
                ),
                // Built unconditionally, and that is not the same as switched on. The marketplace master
                // switch and the go-live checklist decide whether anything may use these rails; the driver
                // only declares that it can. Wiring the capability to the switch would make the checklist
                // check its own precondition, and a checklist that passes because the feature is off is
                // the one shape it must never have.
                new StripeConnectRails(
                    $this->app->make(StripeClient::class),
                    $this->app->make(Repository::class),
                    'stripe',
                ),
            ),
        );

        // A payment account builds a driver of its own: a client with the account's key, and the null engine,
        // because the account charges what it is handed and keeps no subscriptions at Stripe for the install. A
        // charge without a payment method opens Stripe's checkout page on the account, which the account's own
        // hosts may serve.
        $this->app->make(BillingManager::class)->extendAccounts(
            'stripe',
            function (PaymentAccount $account): StripeDriver {
                $client = StripeAccountClient::for($account, $this->apiVersion($this->app));
                $config = $this->app->make(Repository::class);

                return new StripeDriver(
                    new StripePaymentRails(
                        $client,
                        $config,
                        $this->app->make(SupplyRegimeResolver::class),
                        new StripeCheckoutCharge($client, $config, $account->redirectHosts),
                    ),
                    engine: new NullBillingEngine,
                );
            },
        );

        // Stripe signs every event, so an account without a signing secret has none of its webhooks accepted. The
        // mapper reports AccountPaymentChanged and reads an intent back with the account's own key.
        $this->app->make(BillingManager::class)->extendAccountWebhooks(
            'stripe',
            fn (PaymentAccount $account): AccountWebhooks => new AccountWebhooks(
                new StripeWebhookVerifier($this->app->make(Repository::class), secret: $account->webhookSecret ?? ''),
                new StripeAccountWebhookEventMapper(StripeAccountClient::for($account, $this->apiVersion($this->app)), $account->key, $account->testmode),
            ),
        );

        // A shop page that mounts Stripe.js for an account adds these sources to its own policy. They are the same for
        // every account.
        $this->app->make(BillingManager::class)->extendAccountCsp('stripe', static fn (): PaymentCsp => new StripePaymentCsp);
        // An account with a custom domain serves its checkout there, and only its own checkout accepts that host.
        $this->app->make(BillingManager::class)->extendAccountRedirectCsp('stripe', static fn (PaymentAccount $account): PaymentCsp => new RedirectPaymentCsp([...StripeHostedPages::HOSTS, ...$account->redirectHosts]));

        // The payment methods an account has turned on, from its default payment method configuration.
        $this->app->make(BillingManager::class)->extendAccountPaymentMethods(
            'stripe',
            fn (PaymentAccount $account): EnabledPaymentMethods => new StripeEnabledPaymentMethods(StripeAccountClient::for($account, $this->apiVersion($this->app))),
        );

        // Receipts, dunning and credit notes belong to the billing of a SaaS application, which payments-only mode
        // leaves off.
        if (! $this->app->make(BillingManager::class)->paymentsOnly()) {
            $this->registerDefaultEffects($this->app->make(WebhookEffectRegistry::class));
        }

        $this->guardWebhookSecret($this->app);
    }

    /**
     * Wire the package's default webhook effects onto the neutral effect bus so a Stripe app syncs plans,
     * credits add-ons, reverses refunded ones and sends dunning without registering an effect itself.
     * Effects are registered by class, so each is dispatched as its own queued job — isolated, retried and
     * recorded on its own. A consuming app registers further effects on the same registry.
     */
    private function registerDefaultEffects(WebhookEffectRegistry $registry): void
    {
        $registry->on(SubscriptionStateChanged::class, SyncPlanFromSubscription::class);
        // A consumer's annual subscription is arranged to go on monthly once its year ends. Its own job, read from the event,
        // so it neither waits for the plan sync nor depends on its order.
        $registry->on(SubscriptionStateChanged::class, ArrangeMonthlyAfterAnnualTerm::class);
        // A cancellation is only worth telling the customer about together with the date their access ends,
        // so this one keys on the grace state; it runs beside the plan sync, isolated in its own job.
        $registry->on(SubscriptionStateChanged::class, SendSubscriptionCanceledNotice::class);
        // …and its counterpart: the subscription is live. Deduped once per subscription, so recovering from
        // past_due back to active does not welcome the customer a second time.
        $registry->on(SubscriptionStateChanged::class, SendSubscriptionActivatedNotice::class);
        // The contract confirmation German law asks for before the service begins, where the operator named the view
        // with their part of it. Its own job and its own key, so the welcome above never waits on the operator's view.
        $registry->on(SubscriptionStateChanged::class, SendContractConfirmation::class);
        $registry->on(AddonPurchased::class, CreditAddonPurchase::class);
        // After the credit, and the order is a statement rather than a preference: a document is about a
        // sale that happened, and the effect that records what the buyer got should not be waiting behind
        // one that writes paper. Each effect is its own queued job, so neither can take the other down.
        $registry->on(AddonPurchased::class, IssueDocumentForRoutedHostedPurchase::class);
        // Where the routed sale went, from the address the buyer entered on the provider's page, which the platform's
        // records of a sale it only arranged read from the sale's row.
        $registry->on(AddonPurchased::class, RecordTheDestinationOfARoutedSale::class);
        // The same routed purchase's commission, brought down to the net where a tax-inclusive price had it taken on the
        // buyer's tax as well. The fee was fixed when the session opened, before the rate existed; the rate is read
        // from the same seam the document reads, and the correction gives the difference back after the commit.
        $registry->on(AddonPurchased::class, TakeHostedPurchaseCommissionOnNet::class);
        // Ownership beside the money, deliberately as a second effect: they are different facts with
        // different lifetimes, and folded together a failure in either half would roll back the other —
        // leaving a buyer charged, credited, and without the row saying they own what they paid for.
        $registry->on(AddonPurchased::class, GrantPurchasedContent::class);
        // The contract confirmation of the purchase, where the operator named the view with their part of it.
        $registry->on(AddonPurchased::class, SendPurchaseConfirmation::class);
        // The invoice of a purchase a local engine sold, raised from the order it wrote when the checkout opened.
        // Neutral like the credit note further down: it acts only where such an order exists, which a Stripe
        // purchase never has, so on this driver it passes every event through untouched.
        $registry->on(AddonPurchased::class, InvoiceLocalPurchase::class);
        // The routed subscription cycle, and the one sale the money ledger never saw. A routed subscription
        // is priced with a rate, so its commission exists once per cycle and only at the provider — which is
        // why this is the first effect in the package that reads from one. It asks the local subscription
        // first and stops there for every unrouted cycle, so an install that routes nothing pays nothing.
        $registry->on(RoutedSubscriptionInvoicePaid::class, RecordRoutedSubscriptionCharge::class);
        // The same cycle an hour earlier, as a draft. A destination subscription can state its rate only as a
        // percentage of the invoice total, the buyer's tax included, and the draft is the one moment the fee can
        // still be set as an amount on the net. It asks the local subscription first, as the effect above does.
        $registry->on(RoutedSubscriptionInvoiceDrafted::class, TakeRoutedCycleCommissionOnNet::class);
        $registry->on(AddonRefunded::class, ReverseAddonPurchase::class);
        // Access beside the money, and switchable independently of it: a refund that leaves the work in place
        // is a real policy, and a build that welded the two together would make it impossible to express.
        $registry->on(AddonRefunded::class, RevokeAccessOnRefund::class);
        // Neutral despite living here with the other defaults: it acts only where the refunded payment
        // leads to an invoice this package raised, which a Stripe invoice never is — Stripe announces its
        // own correction and PersistInvoiceCorrection stores that. A local engine has nobody to announce
        // it, so without this a refunded cycle leaves the books overstating turnover.
        $registry->on(AddonRefunded::class, IssueLocalCreditNote::class);
        $registry->on(PaymentFailed::class, SendDunningNotice::class);
        // A payment the bank held for 3-D Secure: nudge the customer to confirm, or the subscription sits
        // incomplete while they think they subscribed.
        $registry->on(PaymentActionRequired::class, SendPaymentActionRequiredNotice::class);
        // The other half of the money conversation: the package told the customer when their money did not
        // move; this tells them when it did.
        $registry->on(PaymentSucceeded::class, SendPaymentReceipt::class);
        // And the case where the money was not expected at all: a payment against a receivable somebody had
        // already written off as uncollectible. Its own effect rather than a branch in the receipt, because
        // it decides something the receipt has no opinion on -- whether a tax correction was a judgment the
        // future just disagreed with. Inert until an install actually writes something off.
        $registry->on(PaymentSucceeded::class, ReopenWriteOffOnLateReceipt::class);
        $registry->on(InvoiceFinalized::class, PersistInvoice::class);
        // Immediately after it, and the order is load-bearing: the ledger's source is a morph, so the
        // offset is keyed on the invoice record, and the record is what PersistInvoice just wrote. It
        // brings credit the provider spent on its own back onto the ledger this package calls its source
        // of truth — without it the local balance is too high from the first such invoice onward, and it
        // is the balance the account hub shows and a local charge spends from.
        $registry->on(InvoiceFinalized::class, DebitCreditAppliedByProvider::class);
        // A sale Stripe taxed in a country `billing.tax_markets` does not open is undone: the subscription ended,
        // the payment refunded. Inert without a market map, so an install that configured none sees no change.
        $registry->on(SaleCountryReported::class, ReverseSaleIntoClosedMarket::class);
        // What a tax authority's register said about a buyer's tax ID, kept per answer. A no raises
        // TaxIdVerificationFailed with the invoices issued with the charge reversed under that number.
        $registry->on(TaxIdVerificationReported::class, RecordTaxIdVerification::class);
        $registry->on(InvoiceCorrected::class, PersistInvoiceCorrection::class);
        $registry->on(MandateRevoked::class, RevokeMandate::class);
        // The copy of the default card on the owner, kept current when the default changes outside the package: in
        // Stripe's portal, through the bank's card updater, or by removing the card that was the default.
        $registry->on(DefaultPaymentMethodChanged::class, MirrorDefaultPaymentMethod::class);
        // A customer deleted at Stripe takes its reference and the card copy with it, so the next checkout starts a new one.
        $registry->on(CustomerDeleted::class, ForgetDeletedCustomer::class);
        // The hosted page for adding a card only attaches it. This is what makes it the default, for the
        // customer and for every subscription that names a card of its own, so the next retry takes it.
        $registry->on(PaymentMethodCollected::class, AdoptCollectedPaymentMethod::class);
        // Its counterpart, and the reason the pair matters: without this the package could watch charging
        // capability disappear and never watch it arrive, so a mandate would only ever be written by
        // whichever code path happened to be looking at the time.
        $registry->on(MandateEstablished::class, StoreMandate::class);
        $registry->on(InvoiceUpcoming::class, FlushUpcomingUsage::class);
        $registry->on(TrialEnding::class, SendTrialEndingNotice::class);

        // The merchant events. Registered unconditionally, and gating the registration on config instead
        // would put a config read on a path that already has a switch above it.
        //
        // Most of them are harmless without the marketplace because the only thing that emits them is the
        // marketplace mapper, which only the merchant endpoint reads, and that endpoint does not exist
        // while the marketplace is off.
        //
        // Two of them are not reached that way, and the distinction matters because it is the safety
        // argument. `RoutedChargeConfirmed` and `RoutedChargeAbandoned` are emitted by the platform mapper
        // (StripeWebhookEventMapper::routedChargeEvents()), on the ordinary platform webhook endpoint that
        // exists whenever the Stripe driver is active — marketplace or not. The marketplace mapper never
        // constructs them.
        //
        // They are still harmless, for a different reason, and it is worth naming rather than inheriting:
        // the effect matches the provider's reference against a routed charge this package itself wrote,
        // so an event naming a payment it never routed finds nothing and does nothing. An ordinary
        // one-time checkout carries no invoice either and reaches the same effect — SettleRoutedCharge-
        // OnConfirmation says so in its own docblock. Anyone narrowing that match must know these two
        // arrive on a single-seller install too.
        $registry->on(MerchantAccountUpdated::class, RefreshMerchantCapabilities::class);
        $registry->on(MerchantAccountDeauthorized::class, MarkMerchantDeauthorized::class);
        $registry->on(RoutedChargeConfirmed::class, SettleRoutedChargeOnConfirmation::class);
        $registry->on(RoutedChargeAbandoned::class, SettleRoutedChargeOnConfirmation::class);
        // A card paid at the counter is documented when the provider confirms it, with the tax decided when the
        // sale went onto the reader. A sale taken off the reader closes without a receipt.
        $registry->on(InPersonSalePaid::class, DocumentInPersonSale::class);
        $registry->on(InPersonSaleCanceled::class, CloseInPersonSale::class);
        // A reversal the provider performed on its own. Registered beside the chargeback effects because it
        // answers the same question from the other direction: money that left the merchant without this
        // platform asking for it.
        $registry->on(MerchantTransferReversedByProvider::class, RecordProviderTransferReversal::class);
        $registry->on(MerchantPayoutFailed::class, RecordFailedMerchantPayout::class);
        $registry->on(ChargebackReceived::class, RecordProviderFee::class);
        // Every opened case is kept, because the networks count a dispute when it is raised and the package
        // otherwise holds only the lost ones. DisputeRates reads the record against the payments it arose over.
        $registry->on(DisputeOpened::class, RecordOpenedDispute::class);
        // A lost dispute ends access too. Its own effect rather than a branch in the fee one, for the same
        // reason ownership is separate from crediting: different facts, and a failure in one must not undo
        // the other.
        $registry->on(ChargebackReceived::class, RevokeAccessOnChargeback::class);
        // And the money side: the correcting documents the lost dispute owes. Its own effect again, because
        // it is the one that must distinguish which legs are corrected -- a fraud loss corrects the buyer's
        // side only, while a supply the buyer never received corrects the creator's settlement with it.
        $registry->on(ChargebackReceived::class, CorrectChainOnChargeback::class);
        // And the money itself. Its own effect for the third time, and for a reason the other two do not
        // have: it has to reach the provider, which an effect cannot do from inside the transaction it runs
        // in. So it claims here and spends in a job, as every effect that reaches the provider does.
        $registry->on(ChargebackReceived::class, ClaimChargebackClawback::class);
        // A chargeback the bank takes back gives back the access it ended and the add-on purchase it reversed, and charges
        // again on an invoice of its own what a locally raised invoice was credited for it. Only Mollie reports one, from
        // the daily reconciliation, because only there is a chargeback reported before the bank decides.
        $registry->on(ChargebackReversed::class, RestoreAccessOnChargebackReversal::class);
        $registry->on(ChargebackReversed::class, RestoreAddonPurchaseOnChargebackReversal::class);
        $registry->on(ChargebackReversed::class, ReinstateLocalInvoiceOnChargebackReversal::class);
    }

    /**
     * In production with Stripe active, refuse to boot without the webhook signing secret of the installation's
     * own Stripe account, and of the marketplace endpoint where the marketplace is on.
     *
     * Without its secret the own endpoint rejects every delivery, and the events that move money and access go
     * unread with nothing failing in front of whoever deployed. A payments-only installation without a Stripe
     * key of its own has no such account: its merchants' events arrive on their own endpoints, signed with their
     * own secrets, and nothing signs for the own one. It is not asked for a secret nobody signs with.
     */
    private function guardWebhookSecret(Application $app): void
    {
        $config = $app->make(Repository::class);

        $stripeActive = (bool) $config->get('billing.enabled', true)
            && $config->get('billing.default', 'stripe') === 'stripe';

        if (! $stripeActive) {
            return;
        }

        $guard = $app->make(WebhookSecretGuard::class);

        if (! $app->make(BillingManager::class)->paymentsOnly() || $this->apiKey($app) !== null) {
            $secret = $config->get('cashier.webhook.secret');

            $guard->ensureConfigured(
                'stripe',
                $app->environment(),
                is_string($secret) && $secret !== '' ? $secret : null,
            );
        }

        if (! (bool) $config->get('billing.marketplace.enabled', false)) {
            return;
        }

        // The merchant endpoint has its own secret, and a marketplace running without it is the quietest
        // possible failure: every merchant event fails verification, so the capability flags never
        // move — a merchant who lost their payout capability keeps being paid, and nothing anywhere reports
        // an error. Refuse to boot instead.
        $merchantSecret = $config->get(StripeMarketplaceWebhookVerifier::SECRET_KEY);

        $guard->ensureConfigured(
            'stripe (marketplace)',
            $app->environment(),
            is_string($merchantSecret) && $merchantSecret !== '' ? $merchantSecret : null,
        );
    }

    /** The Stripe secret key, or null (never the empty string — the SDK rejects that at construction). */
    private function apiKey(Application $app): ?string
    {
        $secret = $app->make(Repository::class)->get('cashier.secret');

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * The Stripe API version every call and webhook runs against — pinned by the package, not inherited.
     *
     * Stripe versions its API by date, and the shape of a webhook payload follows the version. If the
     * version tracked whatever the installed SDK happens to ship (the SDK's own current constant, which
     * every SDK release rewrites), a routine `composer update` — in the
     * consumer's app, not ours — would silently move the version our mapper parses against. And the failure
     * is silent, not loud: the mapper reads each field defensively and a removed field makes a real billing
     * event quietly not fire. So the version is ours to choose and hold, and a change to it is a change a
     * human makes here, against the live-Stripe suite — never a side effect of updating a dependency.
     */
    private function apiVersion(Application $app): string
    {
        $version = $app->make(Repository::class)->get('billing.stripe.api_version');

        return is_string($version) && $version !== '' ? $version : self::STRIPE_API_VERSION;
    }
}
