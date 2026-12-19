<?php

declare(strict_types=1);

namespace Pushery\Billing;

use Closure;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Cashier\Cashier;
use Livewire\Livewire;
use Override;
use Pushery\Billing\Catalogs\ConfigAddonCatalog;
use Pushery\Billing\Catalogs\ConfigFeatureBullets;
use Pushery\Billing\Catalogs\ConfigPlanCatalog;
use Pushery\Billing\Catalogs\ConfigTierCatalog;
use Pushery\Billing\Catalogs\MeterCatalog;
use Pushery\Billing\Catalogs\SingleMerchantCatalog;
use Pushery\Billing\Console\Commands\AdvanceBuyerProtectionCommand;
use Pushery\Billing\Console\Commands\AdvanceDunningCommand;
use Pushery\Billing\Console\Commands\AnnounceLapsedAttestationsCommand;
use Pushery\Billing\Console\Commands\AnnouncePriceChangesCommand;
use Pushery\Billing\Console\Commands\AnnounceTaxRateCorrectionsCommand;
use Pushery\Billing\Console\Commands\AnnounceUpcomingFilingsCommand;
use Pushery\Billing\Console\Commands\AnnounceVoucherVolumeCommand;
use Pushery\Billing\Console\Commands\ArrangeAnnualTermsCommand;
use Pushery\Billing\Console\Commands\BillingRunCommand;
use Pushery\Billing\Console\Commands\CancelSubscriptionCommand;
use Pushery\Billing\Console\Commands\CheckMetersCommand;
use Pushery\Billing\Console\Commands\CheckTaxRatesCommand;
use Pushery\Billing\Console\Commands\DatevExportCommand;
use Pushery\Billing\Console\Commands\DeemedSupplyRecordsExportCommand;
use Pushery\Billing\Console\Commands\DoctorCommand;
use Pushery\Billing\Console\Commands\EraseOwnerCommand;
use Pushery\Billing\Console\Commands\EscalateSellerDataCommand;
use Pushery\Billing\Console\Commands\ExpireDelinquentSubscriptionsCommand;
use Pushery\Billing\Console\Commands\ExportOwnerCommand;
use Pushery\Billing\Console\Commands\FlushUsageCommand;
use Pushery\Billing\Console\Commands\FreezeRecapitulativeStatementRatesCommand;
use Pushery\Billing\Console\Commands\FreezeReportingRatesCommand;
use Pushery\Billing\Console\Commands\GrantTierCommand;
use Pushery\Billing\Console\Commands\ImportExchangeRateFileCommand;
use Pushery\Billing\Console\Commands\ImportExchangeRatesCommand;
use Pushery\Billing\Console\Commands\ImportSchemeReturnExportCommand;
use Pushery\Billing\Console\Commands\InstallCommand;
use Pushery\Billing\Console\Commands\MarketplacePreflightCommand;
use Pushery\Billing\Console\Commands\MerchantOnboardCommand;
use Pushery\Billing\Console\Commands\MerchantReopenCommand;
use Pushery\Billing\Console\Commands\MerchantStatusCommand;
use Pushery\Billing\Console\Commands\PlatformSupplyRecordsExportCommand;
use Pushery\Billing\Console\Commands\ProbeRatesCommand;
use Pushery\Billing\Console\Commands\PruneBillingCommand;
use Pushery\Billing\Console\Commands\RecapitulativeStatementExportCommand;
use Pushery\Billing\Console\Commands\ReconcileAccountPaymentsCommand;
use Pushery\Billing\Console\Commands\ReconcileCyclePaymentsCommand;
use Pushery\Billing\Console\Commands\ReconcileMerchantJournalCommand;
use Pushery\Billing\Console\Commands\ReconcileMoneyBackCommand;
use Pushery\Billing\Console\Commands\ReconcileTaxStatusCommand;
use Pushery\Billing\Console\Commands\ReconcileUsageCommand;
use Pushery\Billing\Console\Commands\RecordMarketAccessCommand;
use Pushery\Billing\Console\Commands\RefreshMerchantCapabilitiesCommand;
use Pushery\Billing\Console\Commands\ReleaseAbandonedClaimCommand;
use Pushery\Billing\Console\Commands\RemindAnnualTermsCommand;
use Pushery\Billing\Console\Commands\RemindDelinquentSubscriptionsCommand;
use Pushery\Billing\Console\Commands\RemindReattestationsCommand;
use Pushery\Billing\Console\Commands\ReplayWebhooksCommand;
use Pushery\Billing\Console\Commands\ReportingFileCommand;
use Pushery\Billing\Console\Commands\ReportingRunCommand;
use Pushery\Billing\Console\Commands\RestateSettlementsCommand;
use Pushery\Billing\Console\Commands\RetryMerchantTransfersCommand;
use Pushery\Billing\Console\Commands\SyncSubscriptionsCommand;
use Pushery\Billing\Console\Commands\TaxRateCorrectionsCommand;
use Pushery\Billing\Console\Commands\TaxReturnExportCommand;
use Pushery\Billing\Console\Commands\WarnEndingSubscriptionsCommand;
use Pushery\Billing\Console\Commands\WarnEndingTrialsCommand;
use Pushery\Billing\Console\Commands\WarnExpiringCardsCommand;
use Pushery\Billing\Console\Commands\WarnUnestablishedStandingsCommand;
use Pushery\Billing\Consumer\GermanConformityUpdatePolicy;
use Pushery\Billing\Consumer\GermanWithdrawalPolicy;
use Pushery\Billing\Consumer\RunningSubscriptions;
use Pushery\Billing\ContentOwnership\AssumesEverythingAvailable;
use Pushery\Billing\ContentOwnership\DatabaseContentAccessReader;
use Pushery\Billing\ContentOwnership\DisabledContentAccessReader;
use Pushery\Billing\ContentOwnership\GrantsNothingBySubscription;
use Pushery\Billing\ContentOwnership\NoAddonContent;
use Pushery\Billing\ContentOwnership\NoBundles;
use Pushery\Billing\ContentOwnership\NoContentVersions;
use Pushery\Billing\ContentOwnership\NoUpdatePolicyPreferences;
use Pushery\Billing\Contracts\AddonCatalog;
use Pushery\Billing\Contracts\AddonContentMap;
use Pushery\Billing\Contracts\AnnualEarningsCounter;
use Pushery\Billing\Contracts\AppliesScheduledSwaps;
use Pushery\Billing\Contracts\ArrangesAnnualTerms;
use Pushery\Billing\Contracts\ArrearsClock;
use Pushery\Billing\Contracts\ArrearsRoster;
use Pushery\Billing\Contracts\AttachesToContractConfirmation;
use Pushery\Billing\Contracts\BalanceSubscriptionTerms;
use Pushery\Billing\Contracts\BaseInterestRates;
use Pushery\Billing\Contracts\BillingActionUrls;
use Pushery\Billing\Contracts\BillingEntityResolver;
use Pushery\Billing\Contracts\BundleContents;
use Pushery\Billing\Contracts\BuyerPartyResolver;
use Pushery\Billing\Contracts\CanReceiveMoney;
use Pushery\Billing\Contracts\CanTransactMoney;
use Pushery\Billing\Contracts\ChecksVatIds;
use Pushery\Billing\Contracts\ClassifiesReportability;
use Pushery\Billing\Contracts\ConformityUpdatePolicy;
use Pushery\Billing\Contracts\ConsumerWithdrawalPolicy;
use Pushery\Billing\Contracts\ContentAccessReader;
use Pushery\Billing\Contracts\ContentCatalog;
use Pushery\Billing\Contracts\ContentVersions;
use Pushery\Billing\Contracts\CountryEvidencePolicy;
use Pushery\Billing\Contracts\CountsEarnings;
use Pushery\Billing\Contracts\CreatorTaxStatusResolver;
use Pushery\Billing\Contracts\CreditSync;
use Pushery\Billing\Contracts\CrossBorderSalesCounter;
use Pushery\Billing\Contracts\CustomerRegistry;
use Pushery\Billing\Contracts\CycleAmountResolver;
use Pushery\Billing\Contracts\DatevAccountResolver;
use Pushery\Billing\Contracts\DefinesUnionMembership;
use Pushery\Billing\Contracts\DescribesSellerStanding;
use Pushery\Billing\Contracts\DiscountResolver;
use Pushery\Billing\Contracts\DunningGuard;
use Pushery\Billing\Contracts\DunningNotifier;
use Pushery\Billing\Contracts\EInvoice;
use Pushery\Billing\Contracts\EndsNowOnTheOwnersRequest;
use Pushery\Billing\Contracts\ExchangeRateSource;
use Pushery\Billing\Contracts\FeatureBullets;
use Pushery\Billing\Contracts\GoLiveChecklist;
use Pushery\Billing\Contracts\IdentifiesBusinessBuyers;
use Pushery\Billing\Contracts\InternalBalance;
use Pushery\Billing\Contracts\Invoices;
use Pushery\Billing\Contracts\IpCountryResolver;
use Pushery\Billing\Contracts\LateFees;
use Pushery\Billing\Contracts\LedgerBalanceReader;
use Pushery\Billing\Contracts\License;
use Pushery\Billing\Contracts\ListsContracts;
use Pushery\Billing\Contracts\ListsEarningCurrencies;
use Pushery\Billing\Contracts\ListsPaymentAccounts;
use Pushery\Billing\Contracts\MandateNotifier;
use Pushery\Billing\Contracts\MerchantAccountDirectory;
use Pushery\Billing\Contracts\MerchantCatalog;
use Pushery\Billing\Contracts\MerchantDisplayName;
use Pushery\Billing\Contracts\MerchantPartyResolver;
use Pushery\Billing\Contracts\MerchantResolver;
use Pushery\Billing\Contracts\MerchantScopedCustomerDirectory;
use Pushery\Billing\Contracts\MeterInspector;
use Pushery\Billing\Contracts\MovesMerchantShare;
use Pushery\Billing\Contracts\OrderButtonText;
use Pushery\Billing\Contracts\OwnerTimezone;
use Pushery\Billing\Contracts\PausesSubscriptions;
use Pushery\Billing\Contracts\PaymentAccounts;
use Pushery\Billing\Contracts\PaymentActionNotifier;
use Pushery\Billing\Contracts\PaymentMethodNotifier;
use Pushery\Billing\Contracts\PaysOutstandingInvoices;
use Pushery\Billing\Contracts\PdfRenderer;
use Pushery\Billing\Contracts\PlanCatalog;
use Pushery\Billing\Contracts\PlatformFeeResolver;
use Pushery\Billing\Contracts\PreviewsSwaps;
use Pushery\Billing\Contracts\PriceChangeNotifier;
use Pushery\Billing\Contracts\ProductTaxonomy;
use Pushery\Billing\Contracts\ProrationStrategy;
use Pushery\Billing\Contracts\ProvidesTaxRateHistory;
use Pushery\Billing\Contracts\PublishesExchangeRates;
use Pushery\Billing\Contracts\ReadsSubscriptionPayments;
use Pushery\Billing\Contracts\ReceiptNotifier;
use Pushery\Billing\Contracts\ReconfirmsIdentity;
use Pushery\Billing\Contracts\RendersReportingRecord;
use Pushery\Billing\Contracts\ReportingProfile;
use Pushery\Billing\Contracts\ReportsMoneyBackOutcomes;
use Pushery\Billing\Contracts\RetentionHold;
use Pushery\Billing\Contracts\ScheduleHeartbeat;
use Pushery\Billing\Contracts\SeatBilling;
use Pushery\Billing\Contracts\SellerOfRecordResolver;
use Pushery\Billing\Contracts\SellerPartyResolver;
use Pushery\Billing\Contracts\SmallBusinessExemptionValidator;
use Pushery\Billing\Contracts\SmallBusinessIdValidator;
use Pushery\Billing\Contracts\SubscriptionActions;
use Pushery\Billing\Contracts\SubscriptionContentScope;
use Pushery\Billing\Contracts\SubscriptionEndingNotifier;
use Pushery\Billing\Contracts\SubscriptionNotifier;
use Pushery\Billing\Contracts\SubscriptionStateReader;
use Pushery\Billing\Contracts\SuppliesSellerVatRegistrations;
use Pushery\Billing\Contracts\SupplyRegimeResolver;
use Pushery\Billing\Contracts\SuspensionLadder;
use Pushery\Billing\Contracts\SuspensionNotifier;
use Pushery\Billing\Contracts\TaxCalculator;
use Pushery\Billing\Contracts\TaxDisclosurePolicy;
use Pushery\Billing\Contracts\TierCatalog;
use Pushery\Billing\Contracts\TierResolver;
use Pushery\Billing\Contracts\TrialNotifier;
use Pushery\Billing\Contracts\UpcomingInvoice;
use Pushery\Billing\Contracts\UpdatePolicyCatalog;
use Pushery\Billing\Contracts\UsageHistoryProvider;
use Pushery\Billing\Contracts\UsageNotifier;
use Pushery\Billing\Contracts\UsageProvider;
use Pushery\Billing\Contracts\UsageReporter;
use Pushery\Billing\Contracts\VatIdValidator;
use Pushery\Billing\Contracts\WebhookEffectMiddleware;
use Pushery\Billing\Discounts\LayeredDiscountResolver;
use Pushery\Billing\Drivers\Mollie\MollieServiceProvider;
use Pushery\Billing\Drivers\NullCreditSync;
use Pushery\Billing\Drivers\NullCustomerRegistry;
use Pushery\Billing\Drivers\NullInvoices;
use Pushery\Billing\Drivers\NullMeterInspector;
use Pushery\Billing\Drivers\NullSeatBilling;
use Pushery\Billing\Drivers\NullSubscriptionActions;
use Pushery\Billing\Drivers\NullUpcomingInvoice;
use Pushery\Billing\Drivers\Shopify\ShopifyServiceProvider;
use Pushery\Billing\Drivers\Stripe\StripeServiceProvider;
use Pushery\Billing\Dunning\ConfiguredBaseInterestRates;
use Pushery\Billing\Dunning\LadderSuspension;
use Pushery\Billing\Dunning\LocalArrearsClock;
use Pushery\Billing\Dunning\LocalArrearsRoster;
use Pushery\Billing\Dunning\LocalDunningGuard;
use Pushery\Billing\Dunning\NullLateFees;
use Pushery\Billing\Eligibility\AlwaysEligible;
use Pushery\Billing\Eligibility\AlwaysReceivable;
use Pushery\Billing\Entitlements\ConfigLicense;
use Pushery\Billing\Enums\ReservationState;
use Pushery\Billing\Events\BillableAccountDeleting;
use Pushery\Billing\Events\CreatorReattestationDue;
use Pushery\Billing\Events\CreatorTaxStatusChanged;
use Pushery\Billing\Events\FallbackPaymentMethodCharged;
use Pushery\Billing\Events\SellerDataReminderDue;
use Pushery\Billing\Http\Controllers\AccountScriptController;
use Pushery\Billing\Http\Controllers\BillingController;
use Pushery\Billing\Http\Middleware\AccountContentSecurityPolicy;
use Pushery\Billing\Http\Middleware\EnforceDunning;
use Pushery\Billing\Http\Middleware\EnforceQuota;
use Pushery\Billing\Http\Middleware\EnforceSuspension;
use Pushery\Billing\Invoicing\ConfigDatevAccountResolver;
use Pushery\Billing\Invoicing\NullBuyerPartyResolver;
use Pushery\Billing\Invoicing\UnavailablePdfRenderer;
use Pushery\Billing\Invoicing\XRechnungInvoice;
use Pushery\Billing\Listeners\NotifyMerchantOfAutomaticTaxStatusChange;
use Pushery\Billing\Listeners\NotifyMerchantOfReattestationDue;
use Pushery\Billing\Listeners\NotifyMerchantOfSellerDataReminder;
use Pushery\Billing\Listeners\NotifyOwnerOfFallbackCharge;
use Pushery\Billing\Listeners\QueueSettlementRestatements;
use Pushery\Billing\Listeners\RecordSellerDataReminderDelivery;
use Pushery\Billing\Listeners\StopBillingForDeletedAccount;
use Pushery\Billing\Listeners\SyncSeatsOnMembershipChange;
use Pushery\Billing\Livewire\AccountOverview;
use Pushery\Billing\Livewire\AccountRealtime;
use Pushery\Billing\Livewire\BillingAdminConsole;
use Pushery\Billing\Livewire\DangerZone;
use Pushery\Billing\Livewire\DeclarationsAwaitingReview;
use Pushery\Billing\Livewire\InvoiceHistory;
use Pushery\Billing\Livewire\ManageSubscription;
use Pushery\Billing\Livewire\PaymentMethodManager;
use Pushery\Billing\Livewire\PaymentRecovery;
use Pushery\Billing\Livewire\SubscriptionOverview;
use Pushery\Billing\Livewire\UsageHistory;
use Pushery\Billing\Livewire\UsageOverview;
use Pushery\Billing\Marketplace\BalanceSubscriptions;
use Pushery\Billing\Marketplace\BuyerProtectionClock;
use Pushery\Billing\Marketplace\ChargeRoutingConsistencyGuard;
use Pushery\Billing\Marketplace\ConfigPlatformFeeResolver;
use Pushery\Billing\Marketplace\ConfigSellerOfRecordResolver;
use Pushery\Billing\Marketplace\ConfigSellerPartyResolver;
use Pushery\Billing\Marketplace\ConfigSupplyRegimeResolver;
use Pushery\Billing\Marketplace\CreatorTaxDisclosureGuard;
use Pushery\Billing\Marketplace\CreatorTaxStatusHold;
use Pushery\Billing\Marketplace\CreatorTaxStatusLedger;
use Pushery\Billing\Marketplace\DatabaseMerchantAccountDirectory;
use Pushery\Billing\Marketplace\DatabaseMerchantScopedCustomerDirectory;
use Pushery\Billing\Marketplace\DocumentDeliveryLog;
use Pushery\Billing\Marketplace\DocumentNumberAllocator;
use Pushery\Billing\Marketplace\FanReceiptIssuer;
use Pushery\Billing\Marketplace\FanReceiptTierResolver;
use Pushery\Billing\Marketplace\GermanTaxDisclosurePolicy;
use Pushery\Billing\Marketplace\InboundTaxMatrix;
use Pushery\Billing\Marketplace\MarketAllowlist;
use Pushery\Billing\Marketplace\MarketplaceSaleContext;
use Pushery\Billing\Marketplace\MerchantChargeAnnualEarningsCounter;
use Pushery\Billing\Marketplace\MerchantChargeLedgerBalanceReader;
use Pushery\Billing\Marketplace\MerchantPayoutGate;
use Pushery\Billing\Marketplace\NullMerchantDisplayName;
use Pushery\Billing\Marketplace\NullMerchantPartyResolver;
use Pushery\Billing\Marketplace\NullMerchantResolver;
use Pushery\Billing\Marketplace\PartyVatRegistrations;
use Pushery\Billing\Marketplace\ProductClassifier;
use Pushery\Billing\Marketplace\Reporting\DelimitedSellerRecord;
use Pushery\Billing\Marketplace\ReportingPlausibilityRules;
use Pushery\Billing\Marketplace\RoutedChargeLedger;
use Pushery\Billing\Marketplace\RoutedPayment;
use Pushery\Billing\Marketplace\SelfBillingAgreementGuard;
use Pushery\Billing\Marketplace\SelfBillingEngine;
use Pushery\Billing\Marketplace\UnmovedMerchantShares;
use Pushery\Billing\Models\InPersonSaleRecord;
use Pushery\Billing\Models\Referral;
use Pushery\Billing\Models\UsageGrant;
use Pushery\Billing\Models\UsageReservation;
use Pushery\Billing\Notifiers\HubBillingActionUrls;
use Pushery\Billing\Notifiers\LaravelDunningNotifier;
use Pushery\Billing\Notifiers\NoOwnerTimezone;
use Pushery\Billing\Preflight\CheckpointRegistry;
use Pushery\Billing\Preflight\Profiles\GermanProductTaxonomy;
use Pushery\Billing\Preflight\Profiles\GermanReportingProfile;
use Pushery\Billing\Preflight\Profiles\GermanSellerStanding;
use Pushery\Billing\PriceChanges\PriceChanges;
use Pushery\Billing\Proration\DelegatedProrationStrategy;
use Pushery\Billing\Resolvers\ColumnTierResolver;
use Pushery\Billing\Resolvers\ConfigBillingEntityResolver;
use Pushery\Billing\Resolvers\MeteredCycleAmountResolver;
use Pushery\Billing\Resolvers\PlanCycleAmountResolver;
use Pushery\Billing\Resolvers\SubscriptionTierResolver;
use Pushery\Billing\Support\BalanceRoutedLocalSubscriptionActions;
use Pushery\Billing\Support\BalanceRoutedPausingSubscriptionActions;
use Pushery\Billing\Support\BalanceRoutedSubscriptionActions;
use Pushery\Billing\Support\BillingConfigValidator;
use Pushery\Billing\Support\BillingManager;
use Pushery\Billing\Support\ConfigOrderButtonText;
use Pushery\Billing\Support\CustodyGuard;
use Pushery\Billing\Support\CyclePaymentReconciler;
use Pushery\Billing\Support\DeclaredBusinessBuyers;
use Pushery\Billing\Support\GoLivePreflightGuard;
use Pushery\Billing\Support\LanguageFallbackLoader;
use Pushery\Billing\Support\LocalSubscriptionPayments;
use Pushery\Billing\Support\LocalSubscriptionStateReader;
use Pushery\Billing\Support\MarketplaceSupportGuard;
use Pushery\Billing\Support\MeteringSupportGuard;
use Pushery\Billing\Support\NoConfirmationDocuments;
use Pushery\Billing\Support\NoPaymentAccounts;
use Pushery\Billing\Support\NoRetentionHolds;
use Pushery\Billing\Support\NoWebhookEffectMiddleware;
use Pushery\Billing\Support\NullScheduleHeartbeat;
use Pushery\Billing\Support\PasswordOrEmailReconfirmation;
use Pushery\Billing\Support\PaymentsModeSchema;
use Pushery\Billing\Support\PruneExpiredCacheKeys;
use Pushery\Billing\Support\RetentionFloorGuard;
use Pushery\Billing\Support\RetentionMatrix;
use Pushery\Billing\Support\TaxSupportGuard;
use Pushery\Billing\Tax\CoverageMap;
use Pushery\Billing\Tax\DatabaseExchangeRateSource;
use Pushery\Billing\Tax\DatedTaxRateTable;
use Pushery\Billing\Tax\DeemedSupplyOfGoodsTaxDecision;
use Pushery\Billing\Tax\DelegatingSmallBusinessExemptionValidator;
use Pushery\Billing\Tax\DistanceSaleThresholdMonitor;
use Pushery\Billing\Tax\EcbRatePublisher;
use Pushery\Billing\Tax\EuOssTaxCalculator;
use Pushery\Billing\Tax\FreezeExchangeRateOnDocument;
use Pushery\Billing\Tax\InvoiceCrossBorderSalesCounter;
use Pushery\Billing\Tax\NoExchangeRateSource;
use Pushery\Billing\Tax\NullIpCountryResolver;
use Pushery\Billing\Tax\NullSmallBusinessIdValidator;
use Pushery\Billing\Tax\NullVatIdValidator;
use Pushery\Billing\Tax\PaymentCountryLeadsPolicy;
use Pushery\Billing\Tax\PlaceOfSupplyResolver;
use Pushery\Billing\Tax\ShippedTaxRates;
use Pushery\Billing\Tax\TaxCalculatorFactory;
use Pushery\Billing\Tax\VerdictOnlyVatIdChecks;
use Pushery\Billing\Usage\CounterUsageProvider;
use Pushery\Billing\Usage\DatabaseUsageHistory;
use Pushery\Billing\Usage\NullUsageProvider;
use Pushery\Billing\Usage\NullUsageReporter;
use Pushery\Billing\View\Components\Banner;
use Pushery\Billing\Webhooks\WebhookEffectRegistry;

final class BillingServiceProvider extends ServiceProvider
{
    /** The directory the package's migrations ship in, for both modes. */
    private const string MIGRATIONS = __DIR__.'/../database/migrations/server';

    /**
     * The sections of the config that are catalogs, as dotted paths from the config key: maps whose
     * keys the host chooses, one entry per plan, per document or per signing key. A key that a
     * published catalog leaves out was removed by the host rather than added by a later release, so
     * the merge takes a published catalog as it stands. A catalog the host never published arrives
     * whole from the default. Filled from the shipped default instead, a removed hub entry came back
     * to the sidebar and a renamed zero tier came back as `free`, appended and so ranked above every
     * other tier.
     *
     * @var list<string>
     */
    private const array CATALOG_SECTIONS = ['billing.tiers', 'billing.navigation'];

    /**
     * Whether the bundled migrations are registered automatically. Disable with
     * self::ignoreMigrations() to publish and manage them in the host app instead.
     */
    public static bool $runsMigrations = true;

    public static function ignoreMigrations(): void
    {
        self::$runsMigrations = false;
    }

    #[Override]
    public function register(): void
    {
        // Erasing an owner touches no provider unless the active driver's registry is bound over this and
        // the app has asked for it: deleting a customer at the provider is irreversible.
        $this->app->bind(CustomerRegistry::class, NullCustomerRegistry::class);
        // Credit stays local unless the active driver can mirror it to the provider.
        $this->app->bind(CreditSync::class, NullCreditSync::class);

        $this->mergeConfigRecursivelyFrom(__DIR__.'/../config/billing.php', 'billing');
        $this->mergeConfigRecursivelyFrom(__DIR__.'/../config/account.php', 'account');
        $this->mergeConfigRecursivelyFrom(__DIR__.'/../config/license.php', 'license');

        // A regional locale reads this package's catalog of its language, `pt-BR` from `pt`, in the `billing` namespace
        // only. Registered here so it wraps the loader before the translator is built from it.
        $this->app->extend('translation.loader', static fn (Loader $loader): Loader => new LanguageFallbackLoader($loader, 'billing'));

        // Master switch off → the whole billing surface disappears, including Cashier's own routes
        // (webhook + payment confirmation). Set before Cashier boots so they are never registered. Payments-only
        // mode leaves them out as well: its payments go through payment accounts, never through Cashier.
        $config = $this->app->make(Repository::class);

        if (! (bool) $config->get('billing.enabled', true) || $config->get('billing.mode') === 'payments') {
            Cashier::ignoreRoutes();
        }

        // Without a configuration of its own the manager reads the one of the container at each question, so a
        // configuration a request sets reaches the drivers under Octane, where the manager outlives the request.
        $this->app->singleton(BillingManager::class, static fn (): BillingManager => new BillingManager);

        $this->app->singleton(WebhookEffectRegistry::class, static fn (): WebhookEffectRegistry => new WebhookEffectRegistry);
        $this->app->bind(ScheduleHeartbeat::class, NullScheduleHeartbeat::class);
        $this->app->bind(WebhookEffectMiddleware::class, NoWebhookEffectMiddleware::class);

        // The seller's own coupon rows first, the platform's config map second -- LayeredDiscountResolver says why.
        $this->app->bind(DiscountResolver::class, LayeredDiscountResolver::class);

        // The text beside the order button of a hosted checkout, read from billing.checkout.submit_message. With no
        // entry there a checkout carries no text, so an installation that sets nothing opens the session it did before.
        $this->app->bind(OrderButtonText::class, ConfigOrderButtonText::class);

        // Resolves a DATEV business transaction to its account from the configured chart. The default reads
        // the single-seller revenue account, so the export is byte-identical until a chart is selected.
        $this->app->bind(DatevAccountResolver::class, ConfigDatevAccountResolver::class);

        // The PDF step of the local invoice renderer is a seam: the package produces the invoice HTML but
        // ships no PDF toolchain. The default refuses loudly (bind dompdf/Snappy to enable PDF downloads).
        $this->app->bind(PdfRenderer::class, UnavailablePdfRenderer::class);

        // What a subscription line costs for a cycle. The default reads a fixed line's stored amount and
        // hands a metered one to the resolver named on the line, so nothing rates usage unless something was
        // asked to — a driver that rates remotely keeps doing so, and a local engine binds or names a
        // resolver that rates from the package's own counters.
        $this->app->bind(CycleAmountResolver::class, PlanCycleAmountResolver::class);

        // The resolver that rates a metered line from the package's own counters, with the declared price changes, so a
        // change of a meter's price holds from the day its announcement named. Bound by name, because the container
        // fills an optional parameter of an unbound class with its default rather than building the class.
        $this->app->bind(MeteredCycleAmountResolver::class, fn (Application $app): MeteredCycleAmountResolver => new MeteredCycleAmountResolver(
            $app->make(MeterCatalog::class),
            $app->make(PriceChanges::class),
        ));

        // Marketplace: the seller-of-record posture resolver. Bound always (cheap); only the marketplace
        // paths consult it, and the master switch keeps them unreachable when billing.marketplace.enabled is
        // false, so the single-merchant behavior is unchanged.
        $this->app->bind(SellerOfRecordResolver::class, ConfigSellerOfRecordResolver::class);
        $this->app->bind(SupplyRegimeResolver::class, ConfigSupplyRegimeResolver::class);

        // Who a document names as seller. The default is the platform, so single-seller output is unchanged;
        // a marketplace consumer binds a resolver that names the merchant where the frozen posture calls for
        // it. The e-invoice writers fall back to this same default when no resolver is injected.
        $this->app->bind(SellerPartyResolver::class, ConfigSellerPartyResolver::class);

        // How to read a merchant's own invoice identity, for a self-billed document that names them as
        // seller. There is no default — a merchant's name and address are the consumer's data — so the
        // shipped binding fails closed; a marketplace that self-bills binds a resolver that reads its
        // merchants, and a single-seller install never reaches it.
        $this->app->bind(MerchantPartyResolver::class, NullMerchantPartyResolver::class);

        // The name a buyer knows a merchant by, for what the buyer sees. Not the invoice party above, which on a
        // creator marketplace is the creator's legal name. The default knows no names and answers null, so a
        // notice shows none until the application binds the names its buyers know.
        $this->app->bind(MerchantDisplayName::class, NullMerchantDisplayName::class);

        // Who an invoice of the local engine is addressed to. The customer's name and address are the
        // application's data, so the default knows nobody and answers null; the VAT ID and country a register
        // confirmed reach the document from the tax facts either way.
        $this->app->bind(BuyerPartyResolver::class, NullBuyerPartyResolver::class);

        // What the platform keeps of a routed sale. Behind a contract because a commission is a commercial
        // arrangement and arrangements differ per merchant; the shipped answer is the configured one, which
        // defaults to nothing at all.
        $this->app->bind(PlatformFeeResolver::class, ConfigPlatformFeeResolver::class);

        // Which merchant a checkout routes to, resolved implicitly from the app's own context. The shipped
        // default answers null (a platform sale), so a single-seller install is unrouted and unchanged; a
        // marketplace binds its own resolver. The checkout consults it only when the marketplace is on.
        $this->app->bind(MerchantResolver::class, NullMerchantResolver::class);

        // Routing a payment and recording it, as one operation. Bound explicitly because it needs the active
        // driver, which the container cannot autowire — a driver is resolved by name through the manager,
        // not by type. Without this binding the class would exist and not be reachable, which is the shape
        // of defect this whole layer has been paying for.
        $this->app->bind(RoutedPayment::class, fn (Application $app): RoutedPayment => new RoutedPayment(
            $app->make(BillingManager::class)->driver(),
            $app->make(RoutedChargeLedger::class),
            // The receiving gate, resolved through the container so a consumer that composed one gets it
            // here too. The shipped default is AlwaysReceivable — this binding does not decide who may
            // receive, it makes sure whatever did decide is actually asked on the one path that charges.
            $app->make(CanReceiveMoney::class),
            // The tax-standing gate, likewise resolved rather than constructed here: it reads config and a
            // jurisdiction profile, both of which a consumer can replace. Its own enforcement date decides
            // whether it holds anybody, so wiring it costs an install that has not set one nothing.
            $app->make(CreatorTaxStatusHold::class),
            // The pairing check and the marketplace context that feeds it. Both sibling charge paths already
            // consult these; this one is the only place that reaches PaymentRails::charge() and it did not.
            // The context replaced a bare posture resolver: the derivation it wraps stood in three lanes and
            // one of them had already drifted.
            $app->make(ChargeRoutingConsistencyGuard::class),
            $app->make(MarketplaceSaleContext::class),
            $app->make(Repository::class),
            // The classifier, so "no sale without a classification" is enforced where a sale happens rather
            // than only where somebody remembers to ask. It refused correctly and unreachably until this
            // path was obliged to consult it.
            $app->make(ProductClassifier::class),
            // The buyer's document and the rule that decides its tier. Wired here for the same reason as
            // everything above it: this path took the money and issued nothing, and a receipt a consumer
            // has to remember to ask for is a receipt most sales will not have.
            $app->make(FanReceiptIssuer::class),
            $app->make(FanReceiptTierResolver::class),
            // Resolved only if something bound it. A destination-charge install never needs it, and a
            // separate-transfer sale without it throws before the buyer is charged rather than after.
            transfers: $app->bound(MovesMerchantShare::class) ? $app->make(MovesMerchantShare::class) : null,
            // The buyer-protection clock, so the switch can actually stop the transfer. Passed always and
            // consulted only when the switch is on: the clock alone changes nothing, and an install that
            // never turns it on takes the same path it always took.
            protection: $app->make(BuyerProtectionClock::class),
            // The payout gate, so a merchant whose payouts are withheld keeps their share where it is. The
            // parameter is nullable for an instance built by hand, which moves the share as it always did;
            // left to autowiring it would be null here too, and nobody's payouts would ever be withheld.
            payouts: $app->make(MerchantPayoutGate::class),
            // The host's balance, resolved only if something bound it: the package keeps none, and without one a
            // sale paid from a balance is refused before any gate.
            balance: $app->bound(InternalBalance::class) ? $app->make(InternalBalance::class) : null,
        ));

        // Subscriptions paid from the host's balance, renewed by `billing:run`. Bound explicitly, like the clock below:
        // the terms are passed where the host bound them and null otherwise, which stops every renewal, and the
        // dispatcher is passed always, so a renewal is announced on every installation.
        $this->app->bind(BalanceSubscriptions::class, fn (Application $app): BalanceSubscriptions => new BalanceSubscriptions(
            $app->make(RoutedPayment::class),
            $app->make(MerchantCatalog::class),
            $app->make(Repository::class),
            $app->bound(BalanceSubscriptionTerms::class) ? $app->make(BalanceSubscriptionTerms::class) : null,
            $app->make(Dispatcher::class),
        ));

        // A subscription paid from a balance has no provider subscription for the driver to end or resume, so where a
        // balance is bound the driver's actions are wrapped: such a subscription goes to `BalanceSubscriptions`, every
        // other one to the driver unchanged. The wrapper declares the same optional abilities the driver's actions do,
        // so no screen loses a pause or an immediate end it offered before.
        $this->app->extend(SubscriptionActions::class, static function (SubscriptionActions $actions, Application $app): SubscriptionActions {
            if (! $app->bound(InternalBalance::class)) {
                return $actions;
            }

            $balances = static fn (): BalanceSubscriptions => $app->make(BalanceSubscriptions::class);
            $eligibility = $app->make(CanTransactMoney::class);

            if ($actions instanceof AppliesScheduledSwaps && $actions instanceof PausesSubscriptions && $actions instanceof EndsNowOnTheOwnersRequest) {
                return new BalanceRoutedLocalSubscriptionActions($actions, $balances, $eligibility);
            }

            if ($actions instanceof AppliesScheduledSwaps && $actions instanceof PausesSubscriptions) {
                return new BalanceRoutedPausingSubscriptionActions($actions, $balances, $eligibility);
            }

            return new BalanceRoutedSubscriptionActions($actions, $balances, $eligibility);
        });

        // The clock, with the two seams a release needs, the dispatcher, the ledger and the payout gate. Bound
        // explicitly for the container rule documented below: a nullable parameter with a default gets the default
        // whenever its class is not bound, and nothing binds the ledger or the payout gate. Autowired, a release
        // would record nothing on its sale and never ask whether the merchant's payouts are withheld, silently.
        $this->app->bind(BuyerProtectionClock::class, fn (Application $app): BuyerProtectionClock => new BuyerProtectionClock(
            $app->make(Repository::class),
            $app->bound(MovesMerchantShare::class) ? $app->make(MovesMerchantShare::class) : null,
            $app->bound(MerchantAccountDirectory::class) ? $app->make(MerchantAccountDirectory::class) : null,
            $app->make(Dispatcher::class),
            $app->make(RoutedChargeLedger::class),
            // Asked before a released share moves, for the reason given on the payment above.
            payouts: $app->make(MerchantPayoutGate::class),
            // Where the share of a sale paid from a balance is released to.
            balance: $app->bound(InternalBalance::class) ? $app->make(InternalBalance::class) : null,
        ));

        // The shares that failed to move, bound explicitly for the clock's reason above: nothing binds the payout
        // gate, so autowiring would leave it null, and a retried share would move without asking whether the
        // merchant's payouts are withheld.
        $this->app->bind(UnmovedMerchantShares::class, fn (Application $app): UnmovedMerchantShares => new UnmovedMerchantShares(
            $app->make(RoutedChargeLedger::class),
            $app->bound(MovesMerchantShare::class) ? $app->make(MovesMerchantShare::class) : null,
            $app->bound(MerchantAccountDirectory::class) ? $app->make(MerchantAccountDirectory::class) : null,
            // Asked before a retried share moves, for the reason given on the payment above.
            payouts: $app->make(MerchantPayoutGate::class),
            // Told when a retried share was what a release had been waiting on, so the hold over it finishes.
            protection: $app->make(BuyerProtectionClock::class),
            // Where the share of a sale paid from a balance moves to.
            balance: $app->bound(InternalBalance::class) ? $app->make(InternalBalance::class) : null,
        ));

        // Bound explicitly, and the reason is a container subtlety: the engine's
        // exchange-rate seam is a nullable parameter with a default, and for a class the container has no
        // binding for, Laravel prefers that default over resolving it. So autowiring handed the
        // engine `null` and every foreign-currency settlement went through unfrozen — a seam that exists,
        // resolves in isolation, and never fires. Exactly the shape of defect this layer keeps finding.
        //
        // The registry beside it resolved fine, because it is bound. That asymmetry is what made the
        // failure look like a logic bug rather than a wiring one.
        $this->app->bind(SelfBillingEngine::class, fn (Application $app): SelfBillingEngine => new SelfBillingEngine(
            $app->make(CreatorTaxStatusResolver::class),
            $app->make(InboundTaxMatrix::class),
            $app->make(DocumentNumberAllocator::class),
            $app->make(SelfBillingAgreementGuard::class),
            $app->make(CreatorTaxDisclosureGuard::class),
            $app->make(MerchantPartyResolver::class),
            $app->make(Repository::class),
            $app->make(DocumentDeliveryLog::class),
            $app->make(FreezeExchangeRateOnDocument::class),
            $app->make(CheckpointRegistry::class),
        ));

        // The read-only earnings balance: a pure projection over the routed-charge record, no state of its
        // own and no provider reach. It cannot move money — that is the whole point of shipping it.
        $this->app->bind(LedgerBalanceReader::class, MerchantChargeLedgerBalanceReader::class);
        // The enumeration is a separate binding on purpose, not a widened LedgerBalanceReader: that contract
        // is documented as implementable by a consumer, and adding a method to it would be a fatal error in
        // their class on the next update. Bound to the same projection, so both answers come from one query
        // shape over one table.
        $this->app->bind(ListsEarningCurrencies::class, MerchantChargeLedgerBalanceReader::class);

        // The jurisdiction-neutral per-year earnings count a threshold monitor evaluates. A projection over
        // the same routed-charge record; the profile decides what a limit break means, the count carries none.
        $this->app->bind(AnnualEarningsCounter::class, MerchantChargeAnnualEarningsCounter::class);
        // The same implementation under the window-taking seam. Bound beside the annual one rather than
        // replacing it: the annual contract is implemented outside this package, so it stays resolvable
        // exactly as it was for anybody who binds their own.
        $this->app->bind(CountsEarnings::class, MerchantChargeAnnualEarningsCounter::class);
        // The cross-border pot the distance-sale threshold reads. A projection over the invoices, so it can
        // be rebuilt at any time and come out the same — a stored total drifts the first time a document is
        // corrected, in the direction nobody checks.
        $this->app->bind(CrossBorderSalesCounter::class, InvoiceCrossBorderSalesCounter::class);
        // The monitor itself, bound so the container hands it to the tax basis of a cycle and a purchase, whose
        // parameter is optional: Laravel prefers a parameter's default to building a class nothing bound, and the
        // threshold would then be watched by the doctor and by no document.
        $this->app->bind(DistanceSaleThresholdMonitor::class);

        // Fan-chosen pricing (tips and pay-what-you-want). Both it and the routed pricing it wraps take
        // only the config repository, which the container resolves, so no explicit wiring is needed —
        // and both are inert while the marketplace switch is off.

        // How contradicting country signals settle into one answer. A class rather than a branch in the
        // checkout: the reading is a legal one, and a consumer advised differently swaps it instead of
        // forking. Its version travels with every answer, so a replacement changes what happens next
        // rather than what already happened.
        $this->app->bind(CountryEvidencePolicy::class, PaymentCountryLeadsPolicy::class);

        // The consumer-withdrawal reading, bound to the German one. Behind its own profile, off by
        // default; a consumer elsewhere binds their own and the core stays free of any statute.
        $this->app->bind(ConsumerWithdrawalPolicy::class, GermanWithdrawalPolicy::class);

        // Where a subscription withdrawal finds the payment behind the period in progress. The local answer is the
        // default because it asks no provider; the Stripe provider registered below replaces it, and a local-engine
        // driver puts it back when that driver is the active one.
        $this->app->bind(ReadsSubscriptionPayments::class, LocalSubscriptionPayments::class);

        // The conformity obligation reads from its own profile, bound beside the withdrawal one rather than
        // folded into it: they answer different questions and a jurisdiction may well change one without the
        // other. Neither is live until billing.consumer_rights.profile is set.
        $this->app->bind(ConformityUpdatePolicy::class, GermanConformityUpdatePolicy::class);

        // What a jurisdiction makes of each kind of product. The archetypes are a fact about commerce — a
        // download is a download everywhere — but what follows from one is not, so the consequences live in
        // a profile. Bound to the German reading; a consumer elsewhere binds their own and reads none of it.
        $this->app->bind(ProductTaxonomy::class, GermanProductTaxonomy::class);

        // Which information the active reporting regime asks a seller for. In the profile, never the core:
        // a consumer elsewhere needs entirely different fields, and receiving one country's would be both
        // wrong and a privacy problem — they would be collecting data no law asks them for.
        $this->app->bind(ReportingProfile::class, GermanReportingProfile::class);

        // Who falls under that regime's reporting duty, answered by the same profile. Bound by default so that
        // everything that asks it (the reporting run, and the escalation over missing seller data) can be built
        // on an installation that binds no rule of its own; such an installation classifies by the German rule.
        // A classifier for a jurisdiction without a reporting duty answers ReportabilityReason::NoReportingRegime.
        $this->app->bind(ClassifiesReportability::class, GermanReportingProfile::class);

        // What a seller's standing means for the buyer of a sale the platform arranges: their rights and the
        // document. A jurisdiction's rule, so a profile reading like the ones above.
        $this->app->bind(DescribesSellerStanding::class, GermanSellerStanding::class);

        // Whether a self-billed document may state tax at all, per the creator's standing. In the profile:
        // the consequence of stating it wrongly (the recipient owing the tax) is a jurisdiction's rule, and
        // the whitelist of permitted standings is the German one. The guard that enforces it is neutral.
        $this->app->bind(TaxDisclosurePolicy::class, GermanTaxDisclosurePolicy::class);

        // The receiving side's neutral defaults. Both are bound always and both are inert without the
        // marketplace: nothing routes money to a merchant, so nothing consults the gate, and the directory
        // reads a table a single-seller install never writes to.
        //
        // The default gate permits, matching the paying side's AlwaysEligible. A marketplace consumer binds
        // ComposedReceiveGate with ProviderCapabilityCheck and its own predicates — the fail-closed shape.
        //
        // The go-live checklist now asks whether they did: `ReceivingGateCheckpoint` fails when a live
        // marketplace still resolves this binding to AlwaysReceivable.
        // Bound to a refusal rather than left unbound, and the difference shows at the moment it fires: an
        // unbound contract produces a container error naming an interface, which reads as a wiring mistake
        // in the consumer's app. This produces a sentence saying the package ships no rates, why it ships
        // none, and what to do. A single-currency install never converts and never reaches either.
        //
        // With the local store switched on, the same seam reads the rates the consumer imported. The refusal
        // does not go away, it moves down a level: an empty store still refuses, and now names the currency,
        // the day and the rule that were asked for -- which points at the period nobody imported instead of
        // at the wiring.
        //
        // Read like every other switch here. A typed getter throws on a value that is not a boolean, so a
        // missing key or an uncast `1` from a published file left the seam unresolvable, and self-billing
        // and correction documents failed instead of reaching the refusal.
        $this->app->bind(ExchangeRateSource::class, static fn (Application $app): ExchangeRateSource => (bool) $app
            ->make(Repository::class)
            ->get('billing.tax_exchange_rates.enabled', false)
            ? $app->make(DatabaseExchangeRateSource::class)
            : $app->make(NoExchangeRateSource::class));

        $this->app->bind(CanReceiveMoney::class, AlwaysReceivable::class);
        $this->app->bind(MerchantAccountDirectory::class, static function (Application $app): MerchantAccountDirectory {
            // Read defensively, like every other driver-name read. A misconfigured value must fall back to
            // the shipped driver rather than scope the lookup to an empty provider name, which would resolve
            // every merchant to no account at all — a silent, total denial that looks like nobody onboarded.
            $driver = $app->make(Repository::class)->get('billing.default', 'stripe');

            return new DatabaseMerchantAccountDirectory(is_string($driver) && $driver !== '' ? $driver : 'stripe');
        });

        // The account-scoped customer lookup. Its own contract, so no existing caller can accidentally get
        // multi-account semantics and no marketplace caller can accidentally miss them.
        // A creator's tax standing over time. Bound always and inert without the marketplace: only a routed
        // sale ever asks, and the table a single-seller install never writes to answers "unclarified".
        $this->app->bind(CreatorTaxStatusResolver::class, CreatorTaxStatusLedger::class);

        $this->app->bind(MerchantScopedCustomerDirectory::class, static function (Application $app): MerchantScopedCustomerDirectory {
            $driver = $app->make(Repository::class)->get('billing.default', 'stripe');

            return new DatabaseMerchantScopedCustomerDirectory(is_string($driver) && $driver !== '' ? $driver : 'stripe');
        });

        // The go-live checklist's registry. A singleton, because a consumer adds its own checkpoints to the
        // one instance the checklist will later read; a fresh instance per resolution would silently drop
        // every point the consumer registered and still report the checklist as clear.
        // The retention rules. A singleton, because a consumer declares rules for its own objects on the
        // one instance the prune run will read; a fresh instance per resolution would drop them and prune
        // nothing while reporting a complete rule set.
        $this->app->singleton(RetentionMatrix::class);

        $this->app->singleton(CheckpointRegistry::class);
        $this->app->alias(CheckpointRegistry::class, GoLiveChecklist::class);

        // A singleton for the same reason the checklist is one: a consumer adds its own rules from a service
        // provider, and a fresh instance per resolution would drop them and then report a clean period.
        //
        // `SuppliesSellerRecords` is deliberately not bound here. The seller's own record lives in the
        // consuming application, and the rule that reads it treats an absent binding as a finding rather
        // than as a pass — so an installation that never wired it is told so instead of being told nothing.
        $this->app->singleton(ReportingPlausibilityRules::class);

        // The shipped record format, bound to the contract so a consumer under another duty swaps it for
        // their own rather than switching a foreign one off. It is a complete and deterministic record and
        // deliberately not any authority's wire format — a package that guessed at a schema would produce a
        // file that validates nowhere.
        $this->app->bind(RendersReportingRecord::class, DelimitedSellerRecord::class);

        // VAT-id validation is a seam: the default proves nothing (so the package runs offline and never grants
        // a reverse charge on an unvalidated id), an app that needs real EU B2B zero-rating binds ViesVatIdValidator.
        $this->app->bind(VatIdValidator::class, NullVatIdValidator::class);

        // The register's answer with its details, from whichever validator is bound: one that reads the register
        // answers itself, any other gives its verdict alone, so a validator of the application's own keeps working.
        $this->app->bind(ChecksVatIds::class, static fn (Application $app): ChecksVatIds => VerdictOnlyVatIdChecks::of($app->make(VatIdValidator::class)));

        // The small-business register check. A separate binding from the one above: two registers, two
        // different consequences, and one class answering both would blur the distinction that decides
        // which of them happens. The default contacts nothing, so a bare checkout works offline.
        $this->app->bind(SmallBusinessIdValidator::class, NullSmallBusinessIdValidator::class);

        // The same question for one member state, which is the only form the union's register answers. The
        // default asks the binding above and leaves the member state out, so an implementation bound there keeps
        // answering; binding SmeOnTheWebExemptionValidator here is what reaches the register.
        $this->app->bind(SmallBusinessExemptionValidator::class, DelegatingSmallBusinessExemptionValidator::class);

        // The country-from-address signal. The package ships no geolocation data, so the default answers
        // "nothing to say" — a missing input rather than a failure, since other signals answer the same
        // question and one fewer of them is a weaker answer, not a broken one.
        $this->app->bind(IpCountryResolver::class, NullIpCountryResolver::class);

        $this->app->bind(
            DunningNotifier::class,
            LaravelDunningNotifier::class,
        );

        // The escalating suspension warning and the payment-method-removed notice share the default
        // notifier. A no-op late-fee charger is the default; the active driver (Stripe) rebinds it to one
        // that actually raises a fee.
        $this->app->bind(SuspensionNotifier::class, LaravelDunningNotifier::class);
        $this->app->bind(MandateNotifier::class, LaravelDunningNotifier::class);
        $this->app->bind(TrialNotifier::class, LaravelDunningNotifier::class);
        // The warning before a card expires, a seam of its own like the others, so an application routes it too.
        $this->app->bind(PaymentMethodNotifier::class, LaravelDunningNotifier::class);
        $this->app->bind(PriceChangeNotifier::class, LaravelDunningNotifier::class);
        // The receipt (a payment that did go through) and the cancellation notice with its access-end date
        // — the same default notifier delivers them; an app rebinds either seam on its own.
        $this->app->bind(ReceiptNotifier::class, LaravelDunningNotifier::class);
        $this->app->bind(SubscriptionNotifier::class, LaravelDunningNotifier::class);
        // The reminder before a canceled subscription ends, a seam of its own so an application that implements
        // SubscriptionNotifier keeps working.
        $this->app->bind(SubscriptionEndingNotifier::class, LaravelDunningNotifier::class);
        // The quota warning — the customer hears they are running out before the meter's policy refuses them.
        $this->app->bind(UsageNotifier::class, LaravelDunningNotifier::class);
        $this->app->bind(PaymentActionNotifier::class, LaravelDunningNotifier::class);
        // Where the button of a notice to an owner points: the account hub's screen, unless the application
        // binds an answer that sends some owners to screens of its own.
        $this->app->bind(BillingActionUrls::class, HubBillingActionUrls::class);
        // The zone an owner reads the day of a notice in. None until the application binds an answer: a notice then
        // names the day of the moment as stored, which this package keeps in UTC.
        $this->app->bind(OwnerTimezone::class, NoOwnerTimezone::class);
        // Which owners buy as a business: every owner where `billing.audience` is `business_only`, otherwise the ones that
        // declared themselves one at checkout. An offer only businesses may buy is shown to nobody else, never to everyone.
        $this->app->bind(IdentifiesBusinessBuyers::class, DeclaredBusinessBuyers::class);
        // The base rate default interest is charged above: the dated list in `billing.dunning_interest.base_rates`,
        // until the application binds a source of its own.
        $this->app->bind(BaseInterestRates::class, ConfiguredBaseInterestRates::class);
        // What the confirmation of a contract carries beside its text: nothing, until the application binds the
        // documents of its own, its terms in the version accepted for instance.
        $this->app->bind(AttachesToContractConfirmation::class, NoConfirmationDocuments::class);
        // A seller's VAT registration per member state, from its invoice party until the application binds a
        // record of its own: the document of a deemed supply of goods names the one where the goods are.
        $this->app->bind(SuppliesSellerVatRegistrations::class, PartyVatRegistrations::class);
        // Which payment accounts the application knows, by provider and key. None, until it binds its own: an
        // install that runs one provider from its configuration has no account a webhook could name.
        $this->app->bind(PaymentAccounts::class, NoPaymentAccounts::class);
        // What the acting user proves before the danger zone ends a subscription at once: a password, or the account
        // email of an account without one, until the application binds a factor of its own.
        $this->app->bind(ReconfirmsIdentity::class, PasswordOrEmailReconfirmation::class);
        $this->app->bind(LateFees::class, NullLateFees::class);
        // Which contracts a person can declare a cancellation or a withdrawal for: every running subscription, named
        // after its tier, until the application binds a list of its own.
        $this->app->bind(ListsContracts::class, RunningSubscriptions::class);

        $this->app->bind(
            TierCatalog::class,
            ConfigTierCatalog::class,
        );

        $this->app->bind(
            PlanCatalog::class,
            ConfigPlanCatalog::class,
        );

        $this->app->bind(
            AddonCatalog::class,
            ConfigAddonCatalog::class,
        );

        // The bullets of a pricing card, from `tiers.<key>.features` until the application binds bullets that
        // follow from its own limits.
        $this->app->bind(
            FeatureBullets::class,
            ConfigFeatureBullets::class,
        );

        $this->app->bind(
            MerchantCatalog::class,
            SingleMerchantCatalog::class,
        );

        $this->app->bind(
            SubscriptionStateReader::class,
            LocalSubscriptionStateReader::class,
        );

        // The two halves of the content seam a consumer owns, both fail-closed in the direction that matters
        // for what they answer. No subscription covers any work until somebody says which ones do — a default
        // that guessed would hand out the catalog the day the register is switched on. Availability goes the
        // other way: with no catalog wired there is nothing to ask, and reporting every owned work as taken
        // down would be a false alarm about the one thing a buyer is most sensitive to.
        $this->app->bind(
            SubscriptionContentScope::class,
            GrantsNothingBySubscription::class,
        );

        $this->app->bind(
            ContentCatalog::class,
            AssumesEverythingAvailable::class,
        );

        // Neither a work nor a merchant expresses an update preference until a consumer wires this, so every
        // sale falls through to the configured default. Null at each level means "no preference", not a
        // policy — it is what lets the next level answer.
        $this->app->bind(
            UpdatePolicyCatalog::class,
            NoUpdatePolicyPreferences::class,
        );

        // The register is opt-in at the level of "which of your products is a work", not only at the level
        // of a config flag: the shipped map answers "not a work" to everything, so an install that sells
        // credits or seats writes no ownership rows however many one-off purchases go through.
        $this->app->bind(
            AddonContentMap::class,
            NoAddonContent::class,
        );

        // Same direction for bundles. A package that guessed at bundle membership would hand out works
        // nobody grouped together, so every bundle is empty until a consumer says otherwise.
        $this->app->bind(
            BundleContents::class,
            NoBundles::class,
        );

        // And the version list, for the same reason. Left unbound the contract was findable in the docs and
        // unusable in an app — resolving it threw. An empty list produces the pre-order shape downstream,
        // which the model already expresses, so nothing has to special-case the absence.
        $this->app->bind(
            ContentVersions::class,
            NoContentVersions::class,
        );

        // This is what makes the switch load-bearing. Off, the seam resolves to a reader that answers no to
        // everything — an answer, not a resolution error, so "off" and "miswired" stay distinguishable at the
        // call site.
        $this->app->bind(
            ContentAccessReader::class,
            fn (Application $app): ContentAccessReader => $app->make('config')->get('billing.content_ownership.enabled') === true
                ? $app->make(DatabaseContentAccessReader::class)
                : $app->make(DisabledContentAccessReader::class),
        );

        $this->app->bind(
            BillingEntityResolver::class,
            ConfigBillingEntityResolver::class,
        );

        // The default tier resolver reads the denormalized tier column (config('billing.tier_column')), which the
        // Stripe engine's webhooks keep current. The local engine keeps no such column: nothing on it writes one, so
        // with Mollie active the column answered the zero tier for every paying subscriber, or a tier the owner had
        // long left. There the tier is read from the subscription row, which every local path writes: start, swap,
        // cancellation, dunning and end. An app rebinds this to its own reading in one line. Without a default, the
        // very first metered install threw a BindingResolutionException on app(UsageRecorder::class)->record(...).
        $this->app->bind(
            TierResolver::class,
            static fn (Application $app): TierResolver => $app->make(Repository::class)->get('billing.default', 'stripe') === 'mollie'
                ? $app->make(SubscriptionTierResolver::class)
                : $app->make(ColumnTierResolver::class),
        );

        // Once a tier declares metered components, usage is read from the package's own counters, so
        // what the usage screen shows is exactly what the owner is billed for. An app that meters
        // nothing keeps the unmetered provider — and, with it, no dependency on a TierResolver it never
        // had to bind. Either way an app with its own metering source still rebinds this.
        $this->app->bind(
            UsageProvider::class,
            fn (Application $app): UsageProvider => $app->make(MeterCatalog::class)->meterKeys() === []
                ? $app->make(NullUsageProvider::class)
                : $app->make(CounterUsageProvider::class),
        );

        // Past usage for the UsageHistory screen reads the persisted counters column-authoritatively; a
        // project may bind its own to source history elsewhere.
        $this->app->bind(UsageHistoryProvider::class, DatabaseUsageHistory::class);

        // A driver that cannot meter refuses to report rather than silently billing nothing. The Stripe
        // driver replaces this with its own reporter; the boot guard makes sure a metered tier never
        // runs on a driver that is stuck with this one.
        $this->app->bind(UsageReporter::class, NullUsageReporter::class);

        // Meter verification defaults to "no remote meters" — right for a local-engine driver, which never
        // carries a metered tier past the boot guard. The Stripe driver replaces this with a real inspector.
        $this->app->bind(MeterInspector::class, NullMeterInspector::class);

        // Seat billing defaults to "no seats at the provider" — right for a user-owner app and any driver
        // that does not bill by seat. The Stripe driver replaces this with a real seam.
        $this->app->bind(SeatBilling::class, NullSeatBilling::class);

        // The suspension ladder locks delinquent owners out of configured surfaces (423), reading since when
        // the owner is behind through a seam rather than off this package's own table — so a consumer whose
        // arrears live elsewhere binds their own clock and gets the ladder itself unchanged.
        $this->app->bind(ArrearsClock::class, LocalArrearsClock::class);

        // The other direction of the same question. The clock answers about one relationship, which is what
        // a gate needs; the roster finds them, which is what a sweep needs. Bound separately so an
        // application can replace one without the other — and because until the roster existed, adopting the
        // clock bought the lockout and left the reminder behind.
        $this->app->bind(ArrearsRoster::class, LocalArrearsRoster::class);

        // The host's legal holds. Bound to a default that holds nothing, so an installation that keeps no
        // holds prunes exactly as it did before the seam existed; a host that does keep them binds its own
        // and `billing:prune` stops deleting what it was ordered to preserve.
        $this->app->bind(RetentionHold::class, NoRetentionHolds::class);
        $this->app->bind(SuspensionLadder::class, LadderSuspension::class);

        // The read-only dunning gate: a consumer resolves it to gate a feature on an owner's dunning state
        // (blockingState() is null when nothing blocks). Driver-independent — it reads only the local row.
        $this->app->bind(DunningGuard::class, LocalDunningGuard::class);

        // Entitlement grants (what a tier unlocks) read live from the separate license config.
        $this->app->bind(License::class, ConfigLicense::class);

        // E-invoicing: the dependency-free XRechnung/UBL writer is the baseline (ZUGFeRD is opt-in).
        $this->app->bind(EInvoice::class, XRechnungInvoice::class);

        // Eligibility (age/KYC) is project-specific, so money flows by default; an app gates it by
        // binding the fail-closed ComposedEligibilityGate with its own checks.
        $this->app->bind(CanTransactMoney::class, AlwaysEligible::class);

        // One read of the shipped rate file for the whole application. It is a singleton rather than a
        // per-resolution load because the digest is verified on every load, and hashing a table on every
        // invoice would be a real cost for a file that cannot change while the process runs.
        $this->app->singleton(ShippedTaxRates::class, static fn (): ShippedTaxRates => ShippedTaxRates::shipped());

        $this->app->bind(
            TaxCalculator::class,
            static fn (Application $app): TaxCalculator => new TaxCalculatorFactory(
                $app->make(Repository::class),
                $app->make(CheckpointRegistry::class),
                $app->make(ShippedTaxRates::class),
                // Only a map the host bound: the package ships none, and without one pricing stays as it is.
                $app->bound(CoverageMap::class) ? $app->make(CoverageMap::class) : null,
                // Only a history the host bound: without one, the `history` of billing.tax_matrix answers.
                $app->bound(ProvidesTaxRateHistory::class) ? $app->make(ProvidesTaxRateHistory::class) : null,
            )->make(),
        );

        // The place resolver needs two facts it cannot invent: where the seller is, and which countries
        // share the seller's tax union. Auto-wired it would take null for both — and null seller country
        // means cross-border can never be proven, so a validated business elsewhere would be charged
        // domestic tax and a seller-placed supply would be taxed at the buyer. Neither raises anything.
        $this->app->bind(
            PlaceOfSupplyResolver::class,
            static function (Application $app): PlaceOfSupplyResolver {
                $country = $app->make(Repository::class)->get('billing.company.country');
                $profile = $app->make(CheckpointRegistry::class)->profile();

                return new PlaceOfSupplyResolver(
                    is_string($country) && $country !== '' ? $country : null,
                    $profile instanceof DefinesUnionMembership ? $profile->unionMembers() : null,
                );
            },
        );

        // The tax on the platform's own supply of goods in a sale it is treated as making itself. Read from the tables
        // the calculator prices from, in the same order, and with the installation's distance-sale threshold. The
        // member state the platform is established in decides whether that threshold can reach a sale at all.
        $this->app->bind(
            DeemedSupplyOfGoodsTaxDecision::class,
            static function (Application $app): DeemedSupplyOfGoodsTaxDecision {
                $config = $app->make(Repository::class);
                $tables = new TaxCalculatorFactory(
                    $config,
                    $app->make(CheckpointRegistry::class),
                    $app->make(ShippedTaxRates::class),
                    history: $app->bound(ProvidesTaxRateHistory::class) ? $app->make(ProvidesTaxRateHistory::class) : null,
                );
                $country = $config->get('billing.company.country');

                return new DeemedSupplyOfGoodsTaxDecision(
                    $app->make(ShippedTaxRates::class),
                    $tables->answeringRateMatrix(),
                    $tables->answeringRateHistory() ?? new DatedTaxRateTable,
                    is_string($country) && $country !== '' ? $country : null,
                    $app->make(DistanceSaleThresholdMonitor::class),
                );
            },
        );

        // The proration strategy a driver falls back to, bound here and before the driver below — the
        // order is the whole mechanism, because the driver's own bind() replaces this one.
        //
        // It called itself the package default in two docblocks and nothing bound it. On a Stripe install
        // that is invisible: the driver binds its own strategy a few lines down and the account hub gets a
        // preview. Anywhere else — the disabled clone, a consumer who swapped the driver, the local engines
        // this package is being built toward — `ProrationStrategy` is an interface with no implementation,
        // and the container cannot build one. The swap preview does not degrade; it throws.
        //
        // Which is the wrong failure for what this strategy says: previewing a swap is a nicety, and the
        // honest answer where a provider prorates on its own side is "no local figure" rather than an
        // exception in the middle of a subscription screen.
        $this->app->bind(ProrationStrategy::class, DelegatedProrationStrategy::class);

        // Who publishes the rates this installation imports. Shipped bound to the central bank, so an
        // installation that never thinks about publishers imports the ECB series, and one filing under
        // another jurisdiction's rule can replace the identity without touching the command.
        $this->app->bind(PublishesExchangeRates::class, EcbRatePublisher::class);

        // The shipped default driver registers its own bindings (the Stripe SDK
        // client, the driver factory, and the account-hub/webhook contracts). The
        // future local-engine drivers ship their own providers alongside it.
        $this->app->register(StripeServiceProvider::class);

        // The first local-engine driver, registered alongside rather than instead: `extend()` costs nothing
        // and must not depend on configuration, or an install resolving `driver('mollie')` explicitly would
        // be told it does not exist. Its rebinds are conditional on it being the active driver.
        $this->app->register(MollieServiceProvider::class);

        // Shopify's billing, for an app the Shopify App Store sells. Registered the same way, and rebinds only while
        // it is the active driver.
        $this->app->register(ShopifyServiceProvider::class);

        // No-op façade for a billing-disabled clone. The driver above binds the invoice / subscription
        // contracts to its Stripe impls unconditionally, so with the master switch off we rebind them to safe
        // no-ops: reads answer empty/null, mutations do nothing, and nothing reaches for Stripe keys the clone
        // does not have. (UsageProvider and TierResolver are already provider-free, so they need no rebind.)
        if (! (bool) $this->app->make(Repository::class)->get('billing.enabled', true)) {
            $this->app->bind(SubscriptionActions::class, NullSubscriptionActions::class);
            $this->app->bind(ReadsSubscriptionPayments::class, LocalSubscriptionPayments::class);
            $this->app->bind(UpcomingInvoice::class, NullUpcomingInvoice::class);
            $this->app->bind(Invoices::class, NullInvoices::class);
            // A capability is taken out rather than answered with a no-op, so a host that asks whether it is bound
            // does not offer to pay an invoice nobody can pay.
            $this->app->offsetUnset(PaysOutstandingInvoices::class);
            // Nor is there a subscription whose year could be arranged, or whose change could be priced.
            $this->app->offsetUnset(ArrangesAnnualTerms::class);
            $this->app->offsetUnset(PreviewsSwaps::class);
        }
    }

    /**
     * How long an overlap lock outlives a scheduled run that died holding it, in minutes, by cadence.
     *
     * A run killed outright (SIGKILL, the OOM killer, a container stopped after its grace period) never releases
     * its lock, and the scheduler skips the command until the lock expires: a day, unless the entry names a
     * shorter time. Each value is longer than a run takes and shorter than the cadence allows, so a lost lock
     * costs at most the next run: five minutes for the minutely usage flush, whose claim is safe for a second
     * worker anyway, 55 minutes for the hourly cycle run, which claims each cycle once through the unique
     * (subscription_id, period_start) of its orders, and half a day for a daily command, so the run it skips is
     * never the next day's.
     */
    private const int LOCK_MINUTELY = 5;

    private const int LOCK_HOURLY = 55;

    private const int LOCK_DAILY = 720;

    /**
     * Authorize the owner's private channel, the one the account hub's realtime events broadcast on.
     *
     * The events name a channel per billing owner, and a broadcaster lets a client listen on a private channel only
     * through a callback registered for it. Without one every subscription was refused and the hub never refreshed;
     * with a rule of the application's that admitted more, another owner's stream could be read. This admits exactly
     * the signed-in user whose billing owner, resolved the way the hub resolves it, is the owner the channel names,
     * and only while realtime is on. Registered when broadcasting is first used, so a boot builds no broadcaster.
     */
    private function authorizeOwnerChannel(BroadcastManager $broadcasting): void
    {
        $broadcasting->channel('billing.{ownerType}.{ownerId}', function (?object $user, string $ownerType, string $ownerId): bool {
            if (! $user instanceof Model || ! (bool) $this->app->make(Repository::class)->get('billing.realtime.enabled', false)) {
                return false;
            }

            $owner = $this->app->make(BillingEntityResolver::class)->ownerFor($user);
            $key = $owner->getKey();

            return $owner->getMorphClass() === $ownerType && (is_int($key) || is_string($key)) && (string) $key === $ownerId;
        });
    }

    public function boot(): void
    {
        $this->handTheStateStoreToThePruner();
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'billing');

        // The app-shell banner, a plain Blade component the host drops into its layout, registered beside the views
        // it renders and under no condition. Registered with the account hub, it was missing wherever the hub is not,
        // with billing switched off or without Livewire: Blade then took `billing::banner` for an anonymous component
        // of the same view, which reads `$notice` only the class provides, and every page with the banner failed.
        Blade::component('billing::banner', Banner::class);
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'billing');
        $this->loadRoutesFrom(__DIR__.'/../routes/billing.php');

        // Payments-only mode migrates the two tables it writes, named in PaymentsModeSchema, and full mode the
        // whole directory.
        if (self::$runsMigrations) {
            $this->loadMigrationsFrom($this->paymentsOnly() ? $this->migrationFiles() : self::MIGRATIONS);
        }

        // A receipt from the counter is filed under the sale it documents, by an alias rather than a class name, and
        // the alias is registered here. The alias is no class, so without this entry the receipt's owner cannot be
        // resolved on any host, whether it enforces a morph map or not. A referral reward names the row kept for the
        // application's key for the referral by an alias as well, so its ledger entry names the row the same way on a
        // host that enforces a morph map and on one that replaces the model.
        Relation::morphMap([
            InPersonSaleRecord::MORPH_ALIAS => InPersonSaleRecord::model(),
            Referral::MORPH_ALIAS => Referral::model(),
        ]);

        $this->callAfterResolving(BroadcastManager::class, $this->authorizeOwnerChannel(...));

        // The account hub is part of the master switch: when billing is off, the screens and their routes do
        // not exist at all (a clean no-op clone).
        //
        // The three webhook routes are the exception, and it is deliberate rather than an oversight in the
        // ordering above. `loadRoutesFrom()` runs unconditionally, so `billing/webhook`,
        // `billing/webhook/marketplace` and the address of each payment account,
        // `billing/webhook/{provider}/{account}`, stay mounted with billing off — and
        // all three receivers answer 404 in that state, which is where the switch is actually honored. A
        // provider whose endpoint 404s backs off and retries; one whose endpoint stops resolving is a delivery
        // that fails differently, and an installation that switches billing off for a week should not have to
        // re-register with its provider afterwards.
        //
        // Said explicitly because a consumer reads "the routes do not exist" literally: these three endpoints
        // carry no CSRF middleware (the verifier authenticates by signature instead), so that is exactly the
        // kind of promise somebody stops checking. With billing off, these three are the only routes still mounted.
        if ((bool) $this->app->make(Repository::class)->get('billing.enabled', true)) {
            // A tier that bills for usage on a driver that cannot report it would count every unit and
            // invoice none of them. Refuse to boot instead.
            $this->app->make(MeteringSupportGuard::class)->verify();

            // A local tax mode (eu_oss) on a driver that defers the charge to the provider would compute VAT
            // the provider never collects — a silent under-charge. Refuse to boot instead.
            $this->app->make(TaxSupportGuard::class)->verify();

            // A self-contradictory config (zero_tier not in tiers, a tier pointing at an unknown dimension,
            // dunning rungs out of order) would mis-tier a customer or break a screen silently. Fail loud.
            $this->app->make(BillingConfigValidator::class)->validate();

            // Refuse to boot on a financial-record retention window below the statutory floor: a window set
            // too short would prune tax records too early. EU law leads; keeping data longer is always fine.
            $this->app->make(RetentionFloorGuard::class)->verify();

            // Refuse to boot the platform-held custody mode without a license attestation: holding other
            // people's funds on the platform's own account is a regulated activity, and a config flag alone
            // must never be enough to enable it. A no-op unless the marketplace is on.
            $this->app->make(CustodyGuard::class)->verify();

            // Refuse to boot a marketplace whose driver cannot route money. Read in boot(), never in
            // register(): a driver provider binds at register() time, and a config read there runs before
            // the test harness has applied the environment's config.
            $this->app->make(MarketplaceSupportGuard::class)->verify();

            // Refuse to boot a marketplace whose go-live checklist still has open blocking points. It runs
            // after the support guard on purpose: a driver that cannot route money is one specific fault
            // with one specific fix, and it deserves its own message rather than a line in a checklist.
            $this->app->make(GoLivePreflightGuard::class)->verify();

            // Refuse to boot with a market opened that the local rates cannot price. That combination is
            // dangerous because neither half looks wrong: the market is open, the calculator answers, and
            // the answer is zero — a sale that carries no tax and reports no fault. Checked here so it
            // surfaces on a deploy rather than on somebody's invoice.
            //
            // Only against the local rate table. Under a provider-side tax mode there is nothing here to
            // compare with, and a check that ran anyway would be reporting on a subject it cannot see.
            $this->verifyOpenMarketsArePriced();

            // The account hub is an optional Livewire/WireKit UI: livewire is a suggest + require-dev, not a
            // hard dependency. Register the nine screens and their routes only when Livewire is installed —
            // the billing core (models, webhooks, invoicing, tax, contracts) never needs it, and CheckoutUrls
            // falls back to configured URLs when the hub's own routes are absent.
            //
            // Payments-only mode mounts neither: a shop's buyers have no account to manage here, and the screens
            // would be reachable on every domain the application serves.
            //
            // An application with screens of its own switches either off (`account.enabled`, `billing.admin.enabled`),
            // and the switched-off one registers neither its routes nor its components.
            //
            // The realtime bridge is not one of the hub's screens. It is headless, renders no route and reads nothing
            // the hub sets up, and an application with account screens of its own mounts it in its own layout to have
            // those screens refresh live and show the toasts. So it stays registered with the hub switched off.
            if (class_exists(Livewire::class) && ! $this->app->make(BillingManager::class)->paymentsOnly()) {
                Livewire::component('billing.account-realtime', AccountRealtime::class);

                // The declarations that wait for a person, a screen of its own so that an application without the admin
                // console mounts it in a back office of its own. It authorizes against `billing.admin.ability` like the
                // console, so registering it opens nothing.
                Livewire::component('billing.declarations-awaiting-review', DeclarationsAwaitingReview::class);

                if ($this->switchedOn('account.enabled')) {
                    $this->registerAccountHub();
                }

                // The optional admin console — a separate, admin-gated route, not one of the account-hub
                // screens. Same Livewire-only condition; the billing core never needs it.
                if ($this->switchedOn('billing.admin.enabled')) {
                    $this->registerAdminConsole();
                }
            }

            // The per-surface suspension lockout, applied by the host as
            // ->middleware('billing.suspend:<surface>').
            $router = $this->app->make(Router::class);
            $router->aliasMiddleware('billing.suspend', EnforceSuspension::class);
            // The metered-quota gate, applied as ->middleware('billing.quota:<meter>') (optionally
            // ',<units>') to refuse a request that would take the owner past a blocking allowance.
            $router->aliasMiddleware('billing.quota', EnforceQuota::class);
            // The hard-dunning gate, applied as ->middleware('billing.dunning'): a past-due owner is sent
            // to the payment-recovery screen (browser) or gets a 402 (API). Never put it on the recovery
            // route itself.
            $router->aliasMiddleware('billing.dunning', EnforceDunning::class);

            // Re-sync a team's billed seats whenever its membership changes. The consumer names its own
            // join/leave events; each one drives the queued seat-sync listener.
            $this->registerSeatSyncListeners();

            // Stop live billing the instant an account is being deleted — a deleted owner must never linger
            // as an active, still-charging subscription at the provider. An app dispatches
            // BillableAccountDeleting from its own delete flow; the package's BillingEraser dispatches it too.
            // Payments-only mode has no subscription to stop, and no table to look for one in.
            if (! $this->paymentsOnly()) {
                $this->app->make(Dispatcher::class)->listen(BillableAccountDeleting::class, StopBillingForDeletedAccount::class);
            }

            // Tell an owner when a cycle was paid with their fallback because the default could not pay it. Nothing
            // is owed, but the default still comes first next time, and it just failed.
            $this->app->make(Dispatcher::class)->listen(
                FallbackPaymentMethodCharged::class,
                NotifyOwnerOfFallbackCharge::class,
            );

            // Tell a merchant when the platform changed their tax standing without being asked. The change
            // is not a preference and neither is the notice: it alters what they owe and what their own
            // documents must say, from a date they never saw. Unheard, they keep filing as they were and
            // hear about it from an authority.
            $this->app->make(Dispatcher::class)->listen(
                CreatorTaxStatusChanged::class,
                NotifyMerchantOfAutomaticTaxStatusChange::class,
            );

            // Queue the settlements a corrected standing has made wrong. A standing recorded with a start date
            // in the past changes what every settlement since then should have said, and the documents already
            // issued say something else; `billing:settlements:restate` issues them again.
            $this->app->make(Dispatcher::class)->listen(
                CreatorTaxStatusChanged::class,
                QueueSettlementRestatements::class,
            );

            // Tell a creator that their tax attestation is due, with the date their hold begins. Without it
            // the first they hear of the renewal is the hold itself.
            $this->app->make(Dispatcher::class)->listen(
                CreatorReattestationDue::class,
                NotifyMerchantOfReattestationDue::class,
            );

            // Ask a seller for the details their record is missing, and write down each channel the request
            // actually reached. Both listeners ask the marketplace switch themselves when they run, so a
            // single-seller install sends nothing and records nothing.
            $this->app->make(Dispatcher::class)->listen(
                SellerDataReminderDue::class,
                NotifyMerchantOfSellerDataReminder::class,
            );
            $this->app->make(Dispatcher::class)->listen(
                NotificationSent::class,
                RecordSellerDataReminderDelivery::class,
            );
        }

        if ($this->app->runningInConsole()) {
            $this->registerPublishing();

            // Listed only where the marketplace is on, and decided when the console starts rather than at
            // boot, so the answer follows the configuration a run actually has. A single-seller install has no
            // sellers to chase and its command list stays as it was.
            ConsoleApplication::starting(function (ConsoleApplication $artisan): void {
                if ((bool) $this->app->make(Repository::class)->get('billing.marketplace.enabled', false)) {
                    $artisan->resolveCommands([EscalateSellerDataCommand::class]);
                }
            });
            $this->commands([
                InstallCommand::class,
                BillingRunCommand::class,
                FlushUsageCommand::class,
                WarnExpiringCardsCommand::class,
                WarnEndingTrialsCommand::class,
                AnnouncePriceChangesCommand::class,
                WarnEndingSubscriptionsCommand::class,
                RemindAnnualTermsCommand::class,
                ArrangeAnnualTermsCommand::class,
                AdvanceBuyerProtectionCommand::class,
                AdvanceDunningCommand::class,
                TaxReturnExportCommand::class,
                ImportSchemeReturnExportCommand::class,
                DeemedSupplyRecordsExportCommand::class,
                PlatformSupplyRecordsExportCommand::class,
                RecapitulativeStatementExportCommand::class,
                RecordMarketAccessCommand::class,
                SyncSubscriptionsCommand::class,
                ReplayWebhooksCommand::class,
                EraseOwnerCommand::class,
                ExportOwnerCommand::class,
                PruneBillingCommand::class,
                DoctorCommand::class,
                ReleaseAbandonedClaimCommand::class,
                RetryMerchantTransfersCommand::class,
                AnnounceLapsedAttestationsCommand::class,
                RestateSettlementsCommand::class,
                RemindReattestationsCommand::class,
                ExpireDelinquentSubscriptionsCommand::class,
                RemindDelinquentSubscriptionsCommand::class,
                WarnUnestablishedStandingsCommand::class,
                AnnounceUpcomingFilingsCommand::class,
                AnnounceVoucherVolumeCommand::class,
                ImportExchangeRatesCommand::class,
                ImportExchangeRateFileCommand::class,
                FreezeReportingRatesCommand::class,
                FreezeRecapitulativeStatementRatesCommand::class,
                ReconcileTaxStatusCommand::class,
                ProbeRatesCommand::class,
                CheckTaxRatesCommand::class,
                CheckMetersCommand::class,
                ReconcileMerchantJournalCommand::class,
                ReconcileUsageCommand::class,
                ReconcileMoneyBackCommand::class,
                ReconcileAccountPaymentsCommand::class,
                ReconcileCyclePaymentsCommand::class,
                TaxRateCorrectionsCommand::class,
                AnnounceTaxRateCorrectionsCommand::class,
                DatevExportCommand::class,
                CancelSubscriptionCommand::class,
                GrantTierCommand::class,
                MarketplacePreflightCommand::class,
                MerchantOnboardCommand::class,
                MerchantReopenCommand::class,
                MerchantStatusCommand::class,
                RefreshMerchantCapabilitiesCommand::class,
                ReportingRunCommand::class,
                ReportingFileCommand::class,
            ]);
        }

        // The local-engine cycle advance. A no-op under Stripe; the local engine advances due
        // subscriptions here. Deferred until the scheduler resolves so it costs nothing otherwise.
        //
        // The usage flush runs on its own, far tighter cadence: it hands recorded usage to the provider,
        // and usage that has not reached the provider by the time the cycle's invoice closes is revenue
        // that will not be collected. withoutOverlapping, because two flushers racing the same outbox is
        // how the same units get reported under two identifiers.
        // Captured rather than reached for with the `config()` helper: that helper is Foundation-only, and
        // this package requires focused illuminate/* components instead of the framework. The repository is
        // the live singleton, so a value set after boot is still the value read when the scheduler resolves.
        $scheduleConfig = $this->app->make(Repository::class);

        $heartbeat = $this->app;

        // Asked when the scheduler resolves, after every driver provider has bound what its driver can do.
        $container = $this->app;

        /**
         * Attach the heartbeat to a scheduled entry.
         *
         * Resolved lazily inside the callbacks rather than captured, so an install that binds its own
         * implementation after this provider booted still gets it — and so the default costs nothing.
         *
         * The `before` signal is the one that matters. A command that fails is loud; a command that stops
         * running is not, and only something outside the process noticing an expected ping did not arrive
         * can catch it.
         */
        $withHeartbeat = (static fn (Event $event, string $command): Event => $event
            ->before(static fn () => $heartbeat->make(ScheduleHeartbeat::class)->starting($command))
            ->onSuccess(static fn () => $heartbeat->make(ScheduleHeartbeat::class)->finished($command, true))
            ->onFailure(static fn () => $heartbeat->make(ScheduleHeartbeat::class)->finished($command, false)));

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($scheduleConfig, $withHeartbeat, $container): void {
            // A switched-off billing schedules nothing, and this is the whole guard for every entry below.
            //
            // That includes billing:usage:flush and with it the reclaim of expired usage holds. An application that
            // meters usage for its quotas while billing is off schedules that command itself; with billing off it
            // hands back expired holds and reports nothing.
            //
            // A package running fully dormant -- BILLING_ENABLED=false, migrations ignored, not one `billing_*`
            // table in the database -- would otherwise run every entry against tables that do not exist, and
            // most of them throw on every execution. `billing:usage:flush` is on `everyMinute`, so that alone
            // is about 1,440 failed runs a day per environment.
            //
            // The cost is not the noise. Those runs land in the operator's schedule monitor, and a monitor
            // that is permanently red stops being read -- so the damage is to the channel that has to carry
            // the next real cron failure.
            //
            // Gated at registration rather than inside each command, and the difference is deliberate.
            // Teaching every command to consult the switch would stop the exception and leave a scheduler
            // that still starts a process every minute in order to do nothing. It would also have to be
            // remembered by the next command anybody adds; this cannot be forgotten, because there is one
            // place and everything below it is inside.
            //
            // Read here rather than at boot on purpose: `$scheduleConfig` is the live repository, so an
            // install that sets the switch after this provider booted still gets the answer it configured.
            if (! (bool) $scheduleConfig->get('billing.enabled', true)) {
                return;
            }

            // Payments-only mode schedules the pruning alone. The webhook records of its payment accounts carry
            // personal data and fall under the same retention as every other delivery; the other runs belong to
            // the billing of a SaaS application, which this mode leaves off.
            if ($scheduleConfig->get('billing.mode') === 'payments') {
                $withHeartbeat($schedule->command('billing:prune')->dailyAt('03:30')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:prune');
                self::scheduleCacheKeyPruning($schedule, $withHeartbeat);
                self::scheduleAccountReconcile($schedule, $container, $withHeartbeat);

                return;
            }

            // Every entry below carries two locks, and they answer different questions. withoutOverlapping()
            // keeps a second run from starting while the first is still going on the same node; onOneServer()
            // keeps a second node from starting the same run at all. Without it, a scheduler on two nodes sends
            // every warning, reminder and notice twice. It needs a cache store the nodes share; on a single
            // node, or with a store that is not shared, it changes nothing.
            //
            // withoutOverlapping like the others: a local-engine cycle advance that runs long must not have
            // a second copy start on top of it and double-advance the same due subscriptions.
            //
            // And every entry carries the heartbeat. The scheduler discards a command's output, so the line a sweep
            // prints to say it ran and found nothing reaches nobody there; the heartbeat is the signal a monitor
            // outside the process can watch for, and its absence is the one that matters.
            $withHeartbeat($schedule->command('billing:run')->hourly()->withoutOverlapping(self::LOCK_HOURLY)->onOneServer(), 'billing:run');
            // The payments of the cycles in collection whose webhook did not arrive, read back at the half hour. Planned only
            // where the driver binds the reader, which is where the package's own engine holds a cycle open for its payment.
            if ($container->bound(CyclePaymentReconciler::class)) {
                $withHeartbeat($schedule->command('billing:cycles:reconcile')->hourlyAt(30)->withoutOverlapping(self::LOCK_HOURLY)->onOneServer(), 'billing:cycles:reconcile');
            }
            // Planned where a tier meters something, and also while a hold waits to be handed back or a grant to run
            // out. The flush hands an expired hold back and writes an expired grant off before it reports anything,
            // and an application can hold units with UsageMeter::reserve() and grant them with UsageGrants on a meter
            // no tier names. Without either, a run every minute would read empty tables, or fail without them.
            if ($container->make(MeterCatalog::class)->meterKeys() !== [] || self::usageAwaitsTheFlush()) {
                $withHeartbeat($schedule->command('billing:usage:flush')->everyMinute()->withoutOverlapping(self::LOCK_MINUTELY)->onOneServer(), 'billing:usage:flush');
            }
            // A daily proactive nudge before a card expires — the biggest preventable cause of churn.
            $withHeartbeat($schedule->command('billing:cards:warn')->dailyAt('09:00')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:cards:warn');
            // The same nudge for the trial that has no provider to send one. A subscription trial ends with a
            // provider event; the generic trial is a date on the owner's own row and nothing could ever
            // announce it — which made the mode without a card, the one where the customer has no other
            // signal, the one that ended in silence.
            $withHeartbeat($schedule->command('billing:trials:warn')->dailyAt('09:05')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:trials:warn');
            // And for the period a cancellation leaves: the owner keeps the plan until the end they paid for, and
            // resuming before that day keeps it without a gap, which nothing told them since the cancellation notice.
            $withHeartbeat($schedule->command('billing:subscriptions:warn')->dailyAt('09:10')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:subscriptions:warn');
            // The reminders an annual term is owed: before it ends, before a consumer's first monthly charge, and every six
            // months of the monthly contract it went on as. Daily, after the other reminders.
            $withHeartbeat($schedule->command('billing:annual-terms:remind')->dailyAt('09:20')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:annual-terms:remind');
            // The declared price changes, announced to every running subscription they reach from their day of announcement.
            // Silent while none is declared.
            $withHeartbeat($schedule->command('billing:price-changes:announce')->dailyAt('09:25')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:price-changes:announce');
            // The tax-standing deadline, announced before it bites. Daily and early, because the value of
            // this message is entirely in how much time it leaves: a merchant needs longer to produce a
            // declaration than a checkout takes to fail. It is silent until an operator sets the date.
            $withHeartbeat($schedule->command('billing:tax-holds:warn')->dailyAt('09:15')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:tax-holds:warn');
            // A daily walk up the dunning ladder — escalating warnings + fees for delinquent owners.
            $withHeartbeat($schedule->command('billing:dunning:advance')->dailyAt('09:15')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:dunning:advance');
            // The cure-window half of that ladder, and the half that ends things. A payment failing writes a
            // row somebody can watch; a day passing inside the window writes nothing at all, so without these
            // two the customer hears once — when the payment failed — and then again only when the
            // subscription is gone. The window ends on a calendar day that both read alike, so a window that
            // ends today produces the final notice rather than a countdown that stops at zero, at whatever
            // time each of the two runs. Both select merchant-scoped rows only, so a single-seller install
            // pays two empty queries a day.
            $withHeartbeat($schedule->command('billing:dunning:remind')->dailyAt('09:30')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:dunning:remind');
            $withHeartbeat($schedule->command('billing:dunning:expire')->dailyAt('09:45')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:dunning:expire');
            // The retention clock. Personal data the package no longer needs is not data it may keep.
            $withHeartbeat($schedule->command('billing:prune')->dailyAt('03:30')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:prune');
            self::scheduleCacheKeyPruning($schedule, $withHeartbeat);
            // The drift guard: read the provider's own totals back and compare, and alarm on a backlog held
            // past the point it can still be billed. The flush is quiet about both by design — this is the
            // daily check that surfaces revenue going uncollected.
            $withHeartbeat($schedule->command('billing:usage:reconcile')->dailyAt('04:00')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:usage:reconcile');
            // What became of the refunds and chargebacks the provider's webhook does not report: a refund that failed or
            // was canceled, a chargeback the bank reversed. Registered only where the active driver binds a reader for
            // them, so `schedule:list` shows it where it does something.
            if ($container->bound(ReportsMoneyBackOutcomes::class)) {
                $withHeartbeat($schedule->command('billing:money-back:reconcile')->dailyAt('04:30')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:money-back:reconcile');
            }
            self::scheduleAccountReconcile($schedule, $container, $withHeartbeat);
            // The sweeps of a marketplace's sellers, planned only where the marketplace is switched on, like the
            // escalation and the voucher levels below: a single-seller install has no sellers, no attestations,
            // no creator standing and no buyer-protection hold, and `schedule:list` shows what runs for it.
            $marketplace = (bool) $scheduleConfig->get('billing.marketplace.enabled', false);
            if ($marketplace) {
                // The notice before the hold below: when an attestation's renewal falls due at the year boundary,
                // and again shortly before it runs out.
                $withHeartbeat($schedule->command('billing:tax-holds:remind')->dailyAt('05:55')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:tax-holds:remind');
                // The one hold nothing else can notice. A merchant whose attestation expires is stopped from
                // selling and from being paid without a row changing anywhere — the date passed. Without
                // this sweep they find out by trying to sell. Early, so the notice lands before their day does.
                $withHeartbeat($schedule->command('billing:tax-holds:announce')->dailyAt('06:00')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:tax-holds:announce');
                // The settlements a corrected creator standing has made wrong, issued again.
                $withHeartbeat($schedule->command('billing:settlements:restate')->dailyAt('06:05')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:settlements:restate');
            }
            // Sellers whose record is incomplete: one step of the escalation a day, then the release of what
            // may move again. Gated at registration like the voucher entry below, because a single-seller
            // install has no sellers, and an entry that always no-ops is not what `schedule:list` should show.
            if ((bool) $scheduleConfig->get('billing.marketplace.enabled', false)) {
                $withHeartbeat($schedule->command('billing:seller-data:escalate')->dailyAt('06:10')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:seller-data:escalate');
            }
            // The filing obligations, announced before their day. Daily, because the notice window is
            // measured in days and a weekly sweep would land inside it by chance rather than by design.
            $withHeartbeat($schedule->command('billing:filings:announce')->dailyAt('06:15')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:filings:announce');
            // The corrections a rate learned after the invoice makes, each announced once at the rate of the period's
            // last day. A rate the history learns writes no row, so nothing else would notice. Silent where no dated
            // rate history is configured or bound.
            $withHeartbeat($schedule->command('billing:tax-rates:announce-corrections')->dailyAt('06:20')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:tax-rates:announce-corrections');
            // The voucher-volume levels, the second entry here registered conditionally. Vouchers
            // are off by default and the whole feature waits on a legal question; a schedule entry that ran
            // anyway would query an empty table every morning on every install that never issued a voucher.
            // Gated at registration rather than skipped inside the command, so an operator reading
            // `schedule:list` sees what actually runs for them instead of a line that always no-ops.
            if ((bool) $scheduleConfig->get('billing.marketplace.vouchers.enabled', false)) {
                $withHeartbeat($schedule->command('billing:vouchers:volume')->dailyAt('06:30')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:vouchers:volume');
            }
            // The other event nothing can observe, and this one decides rather than announces. A creator
            // crossing a turnover limit writes no row: enough sales accumulate and a threshold is
            // past, so the moment the flip should have happened is a moment nothing dispatched. Left
            // unrun, a creator who has outgrown their relief keeps issuing tax-free documents, which is
            // knowingly wrong from the breaking sale onward. Just after the announcement, so a standing
            // written here is in place before the next day's selling rather than mid-morning.
            if ($marketplace) {
                $withHeartbeat($schedule->command('billing:tax-status:reconcile')->dailyAt('06:15')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:tax-status:reconcile');
            }
            // The central bank publishes its daily reference rates around 16:00 CET, so the run follows at
            // 17:30 on Frankfurt's clock rather than the application's: in a timezone far enough east, 17:30
            // local comes before the publication, finds no rate for the day, and the day waits for the next
            // run's lookback. Off unless the local rate store is switched on and currencies are listed — the
            // command itself checks both and says which one stopped it, rather than contacting anybody by
            // default.
            $withHeartbeat($schedule->command('billing:exchange-rates:import')->dailyAt('17:30')->timezone('Europe/Berlin')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:exchange-rates:import');
            // The buyer-protection clock. Its two deadlines -- the buyer's silence turning into consent, and
            // the absolute decision date -- are dates, and a date only means something if something reads it.
            // Unscheduled, the hold waits until the provider stops waiting and pays out anyway: the
            // money arrives, so nothing looks broken, and only the promise behind it was empty. The command
            // said "Meant to run daily" in its own docblock while nothing ran it.
            //
            // On the marketplace switch, not on the protection's own: a marketplace that switches the protection
            // off still advances the holds it already took.
            if ($marketplace) {
                $withHeartbeat($schedule->command('billing:protection:advance')->dailyAt('05:00')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:protection:advance');
            }
        });
    }

    /** Register the account-hub Livewire screens and their config-driven routes. */
    private function registerAccountHub(): void
    {
        Livewire::component('billing.account-overview', AccountOverview::class);
        Livewire::component('billing.subscription-overview', SubscriptionOverview::class);
        Livewire::component('billing.manage-subscription', ManageSubscription::class);
        Livewire::component('billing.invoice-history', InvoiceHistory::class);
        Livewire::component('billing.payment-method-manager', PaymentMethodManager::class);
        Livewire::component('billing.usage-overview', UsageOverview::class);
        Livewire::component('billing.usage-history', UsageHistory::class);
        Livewire::component('billing.payment-recovery', PaymentRecovery::class);
        Livewire::component('billing.danger-zone', DangerZone::class);

        // `account.*` is this package's own config, not a global namespace it reaches into, and the
        // asymmetry with `billing.admin.*` twenty lines down is worth spelling out because it has already
        // produced a bug report from somebody reading carefully.
        //
        // The package ships `config/account.php`, merges it under the `account` key in register(), and
        // publishes it with the rest under `--tag=billing-config`. So a consumer changes this by publishing
        // that file and editing it -- not by writing `billing.account.middleware`, which is a key nothing
        // reads. Read in boot(), after the app's config is loaded, so a published file does take effect.
        //
        // Why the account hub gets a top-level file while the admin console lives under `billing.admin`:
        // the hub is a mountable screen set with its own prefix, middleware, view overrides and CSP, and it
        // is the one part of this package a host app re-skins. Splitting it out keeps that surface editable
        // without handing someone the 3,000-line billing config. Whether that trade is still worth the
        // confusion is a consumer-facing naming decision, so it is not changed here.
        $config = $this->app->make(Repository::class);
        $prefix = $config->get('account.prefix', 'account/billing');
        $middleware = $config->get('account.middleware', ['web', 'auth']);
        $middleware = is_array($middleware) ? $middleware : ['web', 'auth'];

        // The scoped CSP always applies to the hub, whatever auth stack the app configures, so the
        // payment element's origins are whitelisted here and nowhere else.
        $middleware[] = AccountContentSecurityPolicy::class;

        Route::middleware($middleware)
            ->prefix(is_string($prefix) ? $prefix : 'account/billing')
            ->group(function (): void {
                Route::get('/', AccountOverview::class)->name('billing.account.overview');
                Route::get('/subscription', SubscriptionOverview::class)->name('billing.account.subscription');
                Route::get('/plan', ManageSubscription::class)->name('billing.account.plan');
                Route::get('/invoices', InvoiceHistory::class)->name('billing.account.invoices');
                // A document download is heavier than a screen render and worth rate-limiting; throttle it
                // per the framework's limiter (60/min). The controller marks the response noindex.
                Route::get('/invoices/{invoiceId}/download', [BillingController::class, 'downloadInvoice'])
                    ->middleware('throttle:60,1')
                    ->name('billing.account.invoice-download');
                Route::get('/payment-methods', PaymentMethodManager::class)->name('billing.account.payment-methods');
                Route::get('/usage', UsageOverview::class)->name('billing.account.usage');
                Route::get('/usage/history', UsageHistory::class)->name('billing.account.usage-history');
                Route::get('/recovery', PaymentRecovery::class)->name('billing.account.recovery');
                Route::get('/danger', DangerZone::class)->name('billing.account.danger');
                Route::get('/portal', [BillingController::class, 'portal'])->name('billing.account.portal');
                Route::get('/checkout/return', [BillingController::class, 'checkoutReturn'])->name('billing.account.checkout-return');
                // The hub's own client scripts, as files of this origin: a host policy with `script-src 'self'`
                // and no `'unsafe-inline'` runs them, where it dropped them inline. See AccountScript.
                Route::get('/scripts/{script}.js', AccountScriptController::class)->name('billing.account.script');
            });
    }

    /**
     * Register the optional admin console: one Livewire component on its own admin-prefixed route. It is
     * not an account-hub screen — it has a stricter gate (the console authorizes every request against the
     * app-defined `billing.admin.ability`, fail-closed) and its own minimal shell, so it stays clear of the
     * customer account screens and their security harness.
     */
    private function registerAdminConsole(): void
    {
        Livewire::component('billing.admin-console', BillingAdminConsole::class);

        $config = $this->app->make(Repository::class);
        $prefix = $config->get('billing.admin.prefix', 'admin/billing');
        $middleware = $config->get('billing.admin.middleware', ['web', 'auth']);
        $middleware = is_array($middleware) ? $middleware : ['web', 'auth'];

        Route::middleware($middleware)
            ->prefix(is_string($prefix) ? $prefix : 'admin/billing')
            ->group(function (): void {
                Route::get('/', BillingAdminConsole::class)->name('billing.admin.console');
            });
    }

    /**
     * Bind the queued seat-sync listener to every membership event the consumer configured. The package does
     * not own those events, so nothing fires until a consumer names them in `billing.seats.membership_events`.
     * Called from boot(); public so the wiring can be verified directly without a second full boot.
     */
    public function registerSeatSyncListeners(): void
    {
        $events = $this->app->make(Repository::class)->get('billing.seats.membership_events', []);
        $dispatcher = $this->app->make(Dispatcher::class);

        foreach (is_array($events) ? $events : [] as $event) {
            if (is_string($event) && $event !== '') {
                $dispatcher->listen($event, SyncSeatsOnMembershipChange::class);
            }
        }
    }

    private function registerPublishing(): void
    {
        // Each group carries its own specific tag and the shared `billing` umbrella tag, so a consumer can
        // publish one asset kind (`--tag=billing-config`) or everything at once (`--tag=billing`).
        $this->publishes([
            __DIR__.'/../config/billing.php' => $this->app->configPath('billing.php'),
            __DIR__.'/../config/account.php' => $this->app->configPath('account.php'),
            __DIR__.'/../config/license.php' => $this->app->configPath('license.php'),
        ], ['billing', 'billing-config']);

        // publishesMigrations (not publishes) rewrites each file with a fresh, monotonically increasing
        // timestamp at publish time, so a consumer who publishes them never gets a dev-era prefix that could
        // sort before one of their own migrations. The package still loadMigrationsFrom() the same directory
        // for the zero-config case; a consumer who publishes should stop the auto-load with
        // BillingServiceProvider::ignoreMigrations() to avoid running both copies.
        //
        // Published again after an update, only the migrations the update added are copied. The fresh timestamp
        // means a copy no longer carries the name vendor:publish looks for, so a directory mapping copied every
        // migration a second time, and `migrate` failed on the first table that already existed. Each migration
        // is therefore registered on its own, onto the copy the host already holds where there is one, which
        // vendor:publish leaves alone and `--force` rewrites in place.
        //
        // Payments-only mode publishes the migrations it runs and no others, so a host that publishes them gets the
        // same two tables the auto-load would have created.
        [$held, $missing] = $this->migrationsToPublish($this->migrationFiles(), $this->app->databasePath('migrations'));

        $this->publishes($held, ['billing', 'billing-migrations']);
        $this->publishesMigrations($missing, ['billing', 'billing-migrations']);

        $this->publishes([
            __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/billing'),
        ], ['billing', 'billing-views']);

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/billing'),
        ], ['billing', 'billing-lang']);
    }

    /**
     * The package's migrations, split into those the host already holds a copy of and those it does not.
     *
     * A copy is found by its name without the timestamp, the only part publishing changes, and is taken for one
     * only where it names a table of this package: a host's own migration may carry a name as plain as
     * `add_erasure_columns`, and taking it for the copy would keep the package's migration out of the host.
     *
     * @param  list<string>  $migrations  the files of the package's migrations
     * @return array{0: array<string, string>, 1: array<string, string>} the held ones onto their copies, then the rest
     */
    private function migrationsToPublish(array $migrations, string $target): array
    {
        $copies = [];

        foreach (glob($target.'/*.php') ?: [] as $file) {
            $copies[$this->withoutTimestamp(basename($file))][] = $file;
        }

        $held = [];
        $missing = [];

        foreach ($migrations as $migration) {
            $name = basename($migration);
            $copy = array_find(
                $copies[$this->withoutTimestamp($name)] ?? [],
                static fn (string $file): bool => str_contains((string) file_get_contents($file), 'billing_'),
            );

            if ($copy === null) {
                $missing[$migration] = $target.'/'.$name;
            } else {
                $held[$migration] = $copy;
            }
        }

        return [$held, $missing];
    }

    /**
     * The files of the migrations the configured mode runs: every one in the directory in full mode, and in
     * payments-only mode the ones {@see PaymentsModeSchema} names.
     *
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        if ($this->paymentsOnly()) {
            return PaymentsModeSchema::migrationFiles(self::MIGRATIONS);
        }

        return glob(self::MIGRATIONS.'/*.php') ?: [];
    }

    /** Whether a switch of the package's own configuration is on, which it is unless set to false. */
    private function switchedOn(string $key): bool
    {
        return $this->app->make(Repository::class)->get($key, true) !== false;
    }

    /**
     * Whether a hold with an expiry waits to be handed back, or a grant to be written off, in the tables of the
     * usage meter. An install without those tables, one that ignores the package's migrations, has neither.
     */
    private static function usageAwaitsTheFlush(): bool
    {
        try {
            return UsageReservation::model()::query()->where('state', ReservationState::Pending)->whereNotNull('expires_at')->exists()
                || UsageGrant::model()::query()->whereNull('expired_at')->exists();
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * The notes of a scheduled swap, its hold and the day a failed arrangement is tried again, live under `billing:`
     * in the store `billing.cache.state_store` names, which can be a store beside the default store. The pruner is
     * handed that store when it is resolved, so an expired note is deleted like every other expired key of the
     * package. It deletes under `billing:` in every store it reaches, so the store comes without a prefix of its own,
     * and where the setting names none, it is the default store, which the pruner reads once.
     */
    private function handTheStateStoreToThePruner(): void
    {
        $this->app->when(PruneExpiredCacheKeys::class)->needs('$also')->give(static function (Application $app): array {
            $store = $app->make(Repository::class)->get('billing.cache.state_store');

            return [['store' => is_string($store) && $store !== '' ? $store : null, 'keys' => []]];
        });
    }

    /**
     * Schedule the pruning of the expired cache entries this package keeps, in either mode.
     *
     * A database or a file store deletes an expired entry only when its key is read again, and the notes of a
     * scheduled swap and the counters of the rate limiter are written under keys nobody reads once their moment has
     * passed. PruneExpiredCacheKeys deletes them from the default store, the store of the rate limiter and the store
     * `billing.cache.state_store` names, and does nothing on a store that expires its entries itself. A callback
     * carries no command, so the entry is named after the class, which the overlap and the one-server lock need.
     *
     * @param  Closure(Event, string): Event  $withHeartbeat
     */
    private static function scheduleCacheKeyPruning(Schedule $schedule, Closure $withHeartbeat): void
    {
        $withHeartbeat($schedule->call(PruneExpiredCacheKeys::class)->name(PruneExpiredCacheKeys::class)->dailyAt('03:45')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:prune-cache-keys');
    }

    /**
     * Schedule the account run where the application lists its accounts, in either mode.
     *
     * Mollie calls no webhook for a refund canceled before it is paid out, and the run that picks such payments up has to
     * know the accounts to read. An application whose PaymentAccounts does not list them gets no entry, so
     * `schedule:list` shows the run only where it does something.
     *
     * @param  Closure(Event, string): Event  $withHeartbeat
     */
    private static function scheduleAccountReconcile(Schedule $schedule, Container $container, Closure $withHeartbeat): void
    {
        if (self::paymentAccounts($container) instanceof ListsPaymentAccounts) {
            $withHeartbeat($schedule->command('billing:accounts:reconcile')->dailyAt('04:40')->withoutOverlapping(self::LOCK_DAILY)->onOneServer(), 'billing:accounts:reconcile');
        }
    }

    /**
     * The application's PaymentAccounts, typed as the contract.
     *
     * The package binds NoPaymentAccounts, which lists nothing, and an application replaces that binding with its own.
     * Read through the contract, whether the bound class lists its accounts stays a question the schedule asks.
     */
    private static function paymentAccounts(Container $container): PaymentAccounts
    {
        return $container->make(PaymentAccounts::class);
    }

    /** Whether the application runs in payments-only mode, as the manager decides it everywhere else. */
    private function paymentsOnly(): bool
    {
        return $this->app->make(BillingManager::class)->paymentsOnly();
    }

    /** A migration's file name without the timestamp it is ordered by. */
    private function withoutTimestamp(string $file): string
    {
        return preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $file) ?? $file;
    }

    /**
     * Every opened market must be one the local rates can price.
     *
     * Scoped to the EU-OSS mode on purpose: it is the only mode with a rate table of its own. A consumer
     * whose rates come from the provider legitimately opens markets this package knows nothing about, and
     * refusing those would be a guard enforcing a limit it invented.
     */
    private function verifyOpenMarketsArePriced(): void
    {
        $config = $this->app->make(Repository::class);

        if ($config->get('billing.tax') !== 'eu_oss') {
            return;
        }

        $country = $config->get('billing.company.country');

        $this->app->make(MarketAllowlist::class)->assertEveryOpenMarketIsPriced(
            new EuOssTaxCalculator(is_string($country) ? $country : null, shipped: $this->app->make(ShippedTaxRates::class))->knowsRateFor(...),
        );
    }

    /**
     * Lay the shipped defaults under a published config file, all the way down.
     *
     * Not `mergeConfigFrom()`, and the difference only shows up months later. Laravel's own
     * merge is a single `array_merge` at the top level, so it asks one question per top-level
     * key: is it there? A host that ran `vendor:publish` has every top-level key, which means
     * a key added inside one of those blocks by a later release never arrives. The block the
     * host published wins whole.
     *
     * That is not a narrow case in this package. Most of the top-level keys the three shipped
     * files carry are maps with settings underneath them -- the payment drivers, the
     * checkout, the dunning schedule, the tax evidence. Every one of them is a block a host
     * has a reason to publish and edit, and every one is a block a later release adds to.
     *
     * The failure is silent in the direction that costs most. Nothing errors and nothing logs:
     * the new setting reads as null, so a feature added in a minor release is off for
     * exactly the hosts who customized that area, and a corrected default never takes effect.
     *
     * Recursing is not enough on its own -- a list is a value, never a structure.
     * `array_merge_recursive()` concatenates lists and `array_replace_recursive()` merges them
     * by index: a host narrowing a shipped ['web', 'auth'] to ['admin'] gets
     * ['web', 'auth', 'admin'] back from the first and ['admin', 'auth'] from the second. Both hand back an entry the host deliberately removed, and on the account
     * middleware that is an access regression rather than a merge. So recursion stops at any
     * list on either side, and the published value stands exactly as written.
     *
     * `array_is_list([])` is true, which is the behavior you want: an empty array is a host
     * saying "none", and descending into it could only re-introduce what it emptied.
     *
     * Recursion stops at a catalog as well, a section named in CATALOG_SECTIONS. Its keys are the
     * host's, so a key missing from the published catalog is one the host removed, and laying the
     * default under it would hand that entry back.
     *
     * A host with a cached config is not merged at runtime: the cache already holds the merge
     * `config:cache` did when it ran. A key a later release adds is missing from it until the host
     * caches again, so a package that reads a nested key needs its read-site fallback to agree with
     * the shipped default.
     *
     * One honest note on scope: `license.php` has no nested map today, so routing it through
     * here changes nothing for it. It is routed through anyway, because the alternative leaves
     * a trap for whoever adds the first one.
     */
    private function mergeConfigRecursivelyFrom(string $path, string $key): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $shipped = require $path;

        $repository = $this->app->make(Repository::class);
        $existing = $repository->get($key);

        // Both sides come off disk or out of the container, so neither is provably string-keyed
        // here -- a config array is just an array. The recursion below is written for exactly
        // that: it asks whether a value is a list, never whether a key is a string.
        $repository->set($key, $this->mergeConfigSections(
            is_array($shipped) ? $shipped : [],
            is_array($existing) ? $existing : [],
            $key.'.',
            self::CATALOG_SECTIONS,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $shipped
     * @param  array<array-key, mixed>  $published
     * @param  string  $path  the dotted path of the two maps, so a catalog section is recognized at any depth
     * @param  list<string>  $catalogs  the dotted paths of the catalogs, which the merge takes as published
     * @return array<array-key, mixed>
     */
    private function mergeConfigSections(array $shipped, array $published, string $path = '', array $catalogs = []): array
    {
        foreach ($shipped as $key => $value) {
            if (! array_key_exists($key, $published)) {
                $published[$key] = $value;

                continue;
            }

            // Recurse only where both sides are maps and the section is no catalog. If either is a
            // list, or the published value is a scalar or an explicit null, what the host wrote
            // stands. An explicit null is a value like any other here, which keeps "set it to null
            // to switch this off" working exactly as the shipped config file describes it.
            if (is_array($value) && is_array($published[$key]) && ! array_is_list($value) && ! array_is_list($published[$key]) && ! in_array($path.$key, $catalogs, true)) {
                $published[$key] = $this->mergeConfigSections($value, $published[$key], $path.$key.'.', $catalogs);
            }
        }

        return $published;
    }
}
