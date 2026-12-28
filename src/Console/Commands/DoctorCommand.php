<?php

declare(strict_types=1);

namespace Pushery\Billing\Console\Commands;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Pushery\Billing\Catalogs\MeterCatalog;
use Pushery\Billing\Consumer\GermanWithdrawalPolicy;
use Pushery\Billing\Consumer\WithdrawalGate;
use Pushery\Billing\Consumer\WithdrawalTypeResolver;
use Pushery\Billing\Contracts\AddonCatalog;
use Pushery\Billing\Contracts\AddonContentMap;
use Pushery\Billing\Contracts\ArrangesAnnualTerms;
use Pushery\Billing\Contracts\BillingActionUrls;
use Pushery\Billing\Contracts\BuyerPartyResolver;
use Pushery\Billing\Contracts\ClassifiesReportability;
use Pushery\Billing\Contracts\ConsumerWithdrawalPolicy;
use Pushery\Billing\Contracts\DefinesUnionMembership;
use Pushery\Billing\Contracts\DescribesSellerStanding;
use Pushery\Billing\Contracts\DunningNotifier;
use Pushery\Billing\Contracts\EInvoice;
use Pushery\Billing\Contracts\IdentifiesBusinessBuyers;
use Pushery\Billing\Contracts\JurisdictionProfile;
use Pushery\Billing\Contracts\MandateNotifier;
use Pushery\Billing\Contracts\PaymentActionNotifier;
use Pushery\Billing\Contracts\PaymentMethodNotifier;
use Pushery\Billing\Contracts\PlanCatalog;
use Pushery\Billing\Contracts\ProductTaxonomy;
use Pushery\Billing\Contracts\ReceiptNotifier;
use Pushery\Billing\Contracts\ReportingProfile;
use Pushery\Billing\Contracts\ScheduleHeartbeat;
use Pushery\Billing\Contracts\SubscriptionActions;
use Pushery\Billing\Contracts\SubscriptionEndingNotifier;
use Pushery\Billing\Contracts\SubscriptionNotifier;
use Pushery\Billing\Contracts\SuppliesBuyerAudiences;
use Pushery\Billing\Contracts\SuppliesProductArchetypes;
use Pushery\Billing\Contracts\SuppliesTaxRates;
use Pushery\Billing\Contracts\SuspensionNotifier;
use Pushery\Billing\Contracts\TaxDisclosurePolicy;
use Pushery\Billing\Contracts\TierCatalog;
use Pushery\Billing\Contracts\TrialNotifier;
use Pushery\Billing\Contracts\UsageNotifier;
use Pushery\Billing\Drivers\Mollie\Sandbox\SandboxMollie;
use Pushery\Billing\Drivers\Stripe\StripeMarketplaceWebhookEventMapper;
use Pushery\Billing\Drivers\Stripe\StripeServiceProvider;
use Pushery\Billing\Drivers\Stripe\StripeWebhookEventMapper;
use Pushery\Billing\Dunning\ConfigDunningLadder;
use Pushery\Billing\Enums\BillingInterval;
use Pushery\Billing\Enums\BuyerAudience;
use Pushery\Billing\Enums\CustomerAudience;
use Pushery\Billing\Enums\OrderStatus;
use Pushery\Billing\Enums\TaxArchetype;
use Pushery\Billing\Enums\VoucherInstrumentType;
use Pushery\Billing\Enums\WithdrawalType;
use Pushery\Billing\Exceptions\InvalidBillingConfig;
use Pushery\Billing\Invoicing\NullBuyerPartyResolver;
use Pushery\Billing\Invoicing\XRechnungInvoice;
use Pushery\Billing\Marketplace\CreditTopUpVolume;
use Pushery\Billing\Marketplace\GermanTaxDisclosurePolicy;
use Pushery\Billing\Marketplace\UnmovedMerchantShares;
use Pushery\Billing\Models\ExchangeRateRecord;
use Pushery\Billing\Models\MerchantCharge;
use Pushery\Billing\Models\Order;
use Pushery\Billing\Models\Subscription;
use Pushery\Billing\Notifiers\HubBillingActionUrls;
use Pushery\Billing\Notifiers\LaravelDunningNotifier;
use Pushery\Billing\Preflight\CheckpointRegistry;
use Pushery\Billing\Preflight\Profiles\GermanProductTaxonomy;
use Pushery\Billing\Preflight\Profiles\GermanReportingProfile;
use Pushery\Billing\Preflight\Profiles\GermanSellerStanding;
use Pushery\Billing\PriceChanges\DeclaredPriceChanges;
use Pushery\Billing\Support\BillingConnection;
use Pushery\Billing\Support\BillingManager;
use Pushery\Billing\Support\BillingSchema;
use Pushery\Billing\Support\KeyedConfig;
use Pushery\Billing\Support\LocalAnnualTerms;
use Pushery\Billing\Support\LocalSubscriptionActions;
use Pushery\Billing\Support\NoBusinessBuyers;
use Pushery\Billing\Support\NullScheduleHeartbeat;
use Pushery\Billing\Support\PaymentsModeSchema;
use Pushery\Billing\Support\TableLookup;
use Pushery\Billing\Tax\DatabaseExchangeRateSource;
use Pushery\Billing\Tax\DistanceSaleThresholdMonitor;
use Pushery\Billing\Tax\ShippedTaxRates;
use Pushery\Billing\Tax\TaxCalculatorFactory;
use Pushery\Billing\Tax\TaxRateMatrix;
use Pushery\Billing\Tax\UnionMembership;
use Pushery\Billing\ValueObjects\ContentReference;
use Pushery\Billing\ValueObjects\DunningLevel;
use Pushery\Billing\ValueObjects\MeteredComponent;
use Pushery\Billing\ValueObjects\Money;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\RateLimitException;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Checks that the Stripe API version the package is pinned to matches what the provider will actually render
 * webhook payloads in — because the pin alone is not enough.
 *
 * The package pins the version it sends on outbound calls (see StripeServiceProvider). But a webhook payload
 * is rendered in the version of the endpoint that receives it (or, when the endpoint has none, the account's
 * default) — a setting that lives at Stripe, not in this codebase. So an endpoint pinned to an older version,
 * or left on the account default while the account drifts, delivers payloads in a shape the mapper was not
 * written for. The mapper reads fields defensively, so the failure is silent: a real billing event just
 * stops firing. This surfaces that drift as an operator- and CI-visible signal (a non-zero exit on mismatch).
 */
#[AsCommand(name: 'billing:doctor')]
final class DoctorCommand extends Command
{
    protected $signature = 'billing:doctor';

    protected $description = 'Check that Stripe webhook endpoints render payloads in the pinned API version';

    /** How old a configured rate table may be before the diagnostic calls it out. */
    private const int RATE_TABLE_MAX_AGE_DAYS = 180;

    /**
     * How old an imported exchange-rate series may be before the diagnostic calls it out.
     *
     * Three days rather than the fourteen at which the money path breaks: two missed daily imports plus a
     * weekend. A limit set at the breaking point reports the incident instead of preventing it.
     */
    private const int RATE_SERIES_MAX_AGE_DAYS = 3;

    public function __construct(private readonly CheckpointRegistry $profiles)
    {
        parent::__construct();
    }

    /** The jurisdiction whose readings ship in the box. */
    private const string SHIPPED_PROFILE = 'de';

    /**
     * How long a claimed-but-uncollected order may sit before it is reported.
     *
     * Generous on purpose: a cycle claimed minutes ago is probably still being charged, and a diagnostic
     * that shouts at ordinary in-flight work teaches an operator to ignore it.
     *
     * Read from the model rather than declared here, because `billing:release-claim` acts on exactly the
     * claims this line reports. Two numbers that must agree and are written down twice are two numbers
     * that will disagree — and the failure would be quiet in both directions: a release acting on cycles
     * nobody was told about, or a report standing with nothing able to act on it.
     */
    private const int STRANDED_ORDER_HOURS = Order::ABANDONED_CLAIM_HOURS;

    /**
     * How long a charge may be in flight before it is worth an operator's attention.
     *
     * Days rather than hours, because that is what a bank debit legitimately takes — SEPA settles over
     * days, and reporting one at six hours would make this line fire on every healthy subscriber. Long
     * enough that anything still here has stopped being ordinary.
     */
    private const int HELD_ORDER_DAYS = 10;

    /**
     * The notifier contracts the shipped notifier answers by default, each a kind of notice to a billing owner.
     *
     * @var list<class-string>
     */
    private const array SHIPPED_NOTIFIER_CONTRACTS = [
        DunningNotifier::class,
        MandateNotifier::class,
        PaymentActionNotifier::class,
        PaymentMethodNotifier::class,
        ReceiptNotifier::class,
        SubscriptionEndingNotifier::class,
        SubscriptionNotifier::class,
        SuspensionNotifier::class,
        TrialNotifier::class,
        UsageNotifier::class,
    ];

    /**
     * The contracts a jurisdiction answers, mapped to the implementation that ships as the default.
     *
     * Listed rather than discovered because the point is the DEFAULT, and a default is a decision somebody
     * made in the service provider — there is nothing in the container to read it back from. A contract added
     * to the provider without a line here is invisible to this check; that is the known cost of the list, and
     * the reason it sits next to the bindings it mirrors rather than in a config file.
     */
    private const array PROFILE_READINGS = [
        ProductTaxonomy::class => GermanProductTaxonomy::class,
        ReportingProfile::class => GermanReportingProfile::class,
        ClassifiesReportability::class => GermanReportingProfile::class,
        DescribesSellerStanding::class => GermanSellerStanding::class,
        TaxDisclosurePolicy::class => GermanTaxDisclosurePolicy::class,
        ConsumerWithdrawalPolicy::class => GermanWithdrawalPolicy::class,
    ];

    public function handle(Repository $config, StripeClient $stripe, AddonCatalog $addons, AddonContentMap $works, DistanceSaleThresholdMonitor $thresholds, UnmovedMerchantShares $unmoved, BillingManager $drivers, BuyerPartyResolver $buyers, WithdrawalGate $withdrawals, WithdrawalTypeResolver $types, IdentifiesBusinessBuyers $businesses, EInvoice $einvoice, TierCatalog $tiers, PlanCatalog $plans, DeclaredPriceChanges $priceChanges): int
    {
        if (! (bool) $config->get('billing.enabled', true)) {
            $this->components->info('Billing is disabled; nothing to check.');

            return self::SUCCESS;
        }

        // One running verdict rather than a code recomposed at each exit. An exit assembled from a subset of
        // the findings — the Stripe-unreachable one, say — would fail the command on an aged rate table while
        // Stripe answers and pass it while Stripe is down. That is the direction that hides: a green doctor
        // during an outage reads as "the tax data is fine".
        //
        // A finding does not stop being true because a later check could not run, so nothing here ever
        // subtracts from $failing.
        //
        // The key type comes first, and reads no table: it is the one setting that has to be right before the
        // tables exist.
        $failing = $this->reportUnrecognizedHostKeyType();

        // Before the first `migrate` no table exists, and that is when this command is run to check what has to
        // be right first. The checks that read a table are skipped then, so the run reaches the ones behind them.
        //
        // Payments-only mode has the two tables PaymentsModeSchema names, and the checks that read the tables of a
        // SaaS billing have nothing to read there.
        $paymentsOnly = $drivers->paymentsOnly();
        $migrated = ! $this->reportMissingTables($paymentsOnly);

        $failing = $this->reportRateTableAge($config) || $failing || ! $migrated;

        $this->reportUnionMembershipAge();

        $this->reportDistanceSaleThresholdAge($thresholds);

        if ($migrated && ! $paymentsOnly) {
            $failing = $this->reportExchangeRateSeriesAge($config) || $failing;
        }

        $this->reportProfileInheritance();

        $this->reportCredentialEnvironment($config);

        $this->reportForeignKeysInThePackageConfig($config);

        $this->reportSynchronousWebhookEffects($config);

        $this->reportUnnamedBuyers($drivers, $buyers);

        $this->reportHubBesideScreensOfYourOwn();

        $this->reportScheduledRunsNobodyWatches();

        $failing = $this->reportWorksTheProfileDoesNotCover($config, $addons, $works, $withdrawals) || $failing;

        $failing = $this->reportAddonsTheCheckoutRefuses($config, $works, $withdrawals, $types) || $failing;

        $failing = $this->reportSinglePurposeTopUpsOnStripe($config, $addons, $works) || $failing;

        $failing = $this->reportPriceChanges($config, $priceChanges) || $failing;

        $this->reportBusinessOffersNobodyIsShown($config, $businesses);
        $this->reportAudience($config);

        $this->reportXRechnungSellerGaps($config, $einvoice);
        $this->reportSellerNumberGaps($config, $paymentsOnly, $addons, $works);

        $this->reportConsumerContractsNobodyConfirms($config, $withdrawals);

        // Folded into $failing rather than carried alongside it: verdict() exists precisely because a
        // check held separately has to be remembered at every exit, and forgetting one is invisible —
        // the command still prints the warning, it just stops counting it.
        if ($migrated && ! $paymentsOnly) {
            $failing = $this->reportStrandedOrders() || $failing;

            $failing = $this->reportUnmovedMerchantShares($unmoved) || $failing;

            $failing = $this->reportOwnersNoNoticeReaches($config) || $failing;
        }

        $failing = $this->reportHostKeyTypeMismatch() || $failing;

        $failing = $this->reportSessionTimeZone() || $failing;

        $failing = $this->reportPricesStripeChargesOtherwise($config, $stripe, $tiers, $plans, $addons, $withdrawals) || $failing;

        $pinned = $this->pinnedVersion($config);

        $this->components->info(OutputFormatter::escape("The package is pinned to Stripe API version {$pinned}."));

        // The endpoints deliver to an install that bills through Stripe and to no other. A package configured for
        // another driver routinely carries a stale Stripe key, and the account behind it is not one this install can
        // be asked to fix, as with the key check above.
        $driver = $config->get('billing.default', 'stripe');

        if ($driver !== 'stripe') {
            $this->components->info(OutputFormatter::escape('The Stripe webhook endpoints are not checked: the active driver is '.(is_string($driver) ? $driver : 'not named').'.'));

            return $this->verdict($failing);
        }

        try {
            $endpoints = $stripe->webhookEndpoints->all(['limit' => 100]);
        } catch (Throwable $e) {
            // A diagnostic never fails the app because it could not reach the provider; it reports and stops.
            $this->components->warn(OutputFormatter::escape('Could not read the Stripe webhook endpoints: '.$e->getMessage()));

            return $this->verdict($failing);
        }

        $drift = 0;
        $gaps = 0;
        $checked = 0;

        foreach ($endpoints->data as $endpoint) {
            $checked++;
            $version = is_string($endpoint->api_version) ? $endpoint->api_version : null;
            $url = $endpoint->url !== '' ? $endpoint->url : $endpoint->id;
            $missing = $this->eventTypesMissingAt($config, $url, $endpoint->offsetExists('enabled_events') ? $endpoint->enabled_events : null);

            if ($missing !== []) {
                // A selection without one of these loses what hangs off it, and nothing else says so: an event that
                // never arrives produces nothing at all.
                $this->components->error(OutputFormatter::escape("{$url} does not receive ".count($missing).' event type(s) the package handles: '.implode(', ', $missing).'.'));
                $gaps++;
            }

            if ($version === null) {
                // No pinned version on the endpoint: its payloads follow the account's default version, which
                // can move under you. Pin it to match, or a later account-wide bump silently changes the shape.
                $this->components->warn(OutputFormatter::escape("{$url} has no pinned version; it follows the account default. Pin it to {$pinned}."));
                $drift++;

                continue;
            }

            if ($version !== $pinned) {
                $this->components->error(OutputFormatter::escape("{$url} renders payloads in {$version}, but the package expects {$pinned}."));
                $drift++;

                continue;
            }

            if ($missing === []) {
                $this->components->info(OutputFormatter::escape("{$url} matches."));
            }
        }

        if ($checked === 0) {
            $this->components->warn('No webhook endpoints are configured at Stripe.');

            return $this->verdict($failing);
        }

        if ($gaps > 0) {
            $this->components->error(OutputFormatter::escape("{$gaps} of {$checked} webhook endpoint(s) miss event types the package handles."));
        }

        if ($drift > 0) {
            $this->components->error(OutputFormatter::escape("{$drift} of {$checked} webhook endpoint(s) do not match the pinned version."));

            return $this->verdict(true);
        }

        if ($gaps > 0) {
            return $this->verdict(true);
        }

        $this->components->info(OutputFormatter::escape("All {$checked} webhook endpoint(s) render payloads in the pinned version."));

        return $this->verdict($failing);
    }

    /**
     * The event types an endpoint of this package does not receive, in the order of the list it is held against.
     *
     * The endpoint's address says which list that is: the platform's own path, or the path of the connected
     * accounts. An endpoint at any other address is not this package's to judge, one subscribed to every event
     * misses nothing, and an endpoint that does not say which events it receives makes no claim to check. With the
     * marketplace enabled, the platform's list includes the types only a routed sale needs.
     *
     * @param  mixed  $enabled  the endpoint's enabled events as the SDK holds them, a list or nothing
     * @return list<string>
     */
    private function eventTypesMissingAt(Repository $config, string $url, mixed $enabled): array
    {
        if (! is_array($enabled) || in_array('*', $enabled, true)) {
            return [];
        }

        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $platform = $config->get('billing.webhook_path');
        $marketplace = $config->get('billing.marketplace.webhook.path');
        $platform = trim(is_string($platform) ? $platform : 'billing/webhook', '/');
        $marketplace = trim(is_string($marketplace) ? $marketplace : 'billing/webhook/marketplace', '/');

        // The marketplace adds to the platform's own list: a routed subscription's commission is set on each cycle's
        // drafted invoice, which arrives on the platform's endpoint and is worth nothing to an install that routes
        // nothing.
        $expected = match ($path) {
            $platform => (bool) $config->get('billing.marketplace.enabled', false)
                ? [...StripeWebhookEventMapper::EVENT_TYPES, ...StripeWebhookEventMapper::MARKETPLACE_EVENT_TYPES]
                : StripeWebhookEventMapper::EVENT_TYPES,
            $marketplace => StripeMarketplaceWebhookEventMapper::EVENT_TYPES,
            default => [],
        };

        $named = [];

        foreach ($enabled as $type) {
            if (is_string($type)) {
                $named[] = $type;
            }
        }

        return array_values(array_diff($expected, $named));
    }

    /**
     * A provider key from the wrong world.
     *
     * The expensive direction is a test key in production, and it is expensive because everything works:
     * checkouts complete, webhooks arrive, invoices are issued, screens look right. No money moves. Nothing
     * throws, so the first report comes from the bank reconciliation, days later.
     *
     * The other direction is cheaper and still worth saying: a live key outside production charges real
     * cards from a staging environment.
     *
     * Warned, not failed, and that is a decision rather than timidity. A test key in a production-like
     * environment is legitimate more often than not -- an acceptance system, a demo tenant, a sandbox
     * deployment that is `production` to Laravel and a playground to everyone else. A check that refuses
     * those gets switched off, and then it protects nothing on the day it would have mattered. The same
     * reasoning keeps it out of the boot path: this is a question for whoever is looking, not a reason to
     * stop an application from starting.
     *
     * Only the active driver's key is read. Judging a key the install does not use would report a finding
     * nobody can act on -- and a package configured for Mollie routinely carries a stale Stripe key.
     */
    private function reportCredentialEnvironment(Repository $config): void
    {
        $driver = $config->get('billing.default', 'stripe');

        // The sandbox needs no key and reads none, so the key says nothing about where money goes: nothing reaches Mollie.
        if ($driver === 'mollie' && SandboxMollie::enabled()) {
            $outcome = $config->get('billing.mollie.sandbox_outcome', 'paid');

            $this->components->warn(OutputFormatter::escape(
                'billing.mollie.sandbox is on: the sandbox answers for Mollie, no payment reaches Mollie, and every payment '
                .'gets the outcome '.(is_string($outcome) ? $outcome : 'paid').'. Switch it off before this install takes real money.',
            ));

            return;
        }

        [$key, $setting] = $driver === 'mollie'
            ? [$config->get('billing.mollie.api_key'), 'billing.mollie.api_key']
            : [$config->get('cashier.secret'), 'cashier.secret'];

        if (! is_string($key) || trim($key) === '') {
            // Absence is a different finding with a different fix, and the credential guard already refuses
            // to boot on it. Saying it twice here would only make this check look like it caught something.
            return;
        }

        $isTest = str_starts_with($key, 'test_') || str_contains($key, '_test_');
        $isLive = str_starts_with($key, 'live_') || str_contains($key, '_live_');

        if ($isTest === $isLive) {
            // Neither shape, or somehow both: an access token, an unusual prefix, a provider that does not
            // encode the world in the key. Silence is right -- guessing from a shape we do not recognize is
            // how a check starts reporting on installs it knows nothing about.
            return;
        }

        $production = $config->get('app.env') === 'production';

        if ($production && $isTest) {
            $this->components->warn(OutputFormatter::escape(
                "{$setting} is a TEST key and this environment is production. Checkouts will complete and no "
                .'money will be taken. If that is deliberate -- an acceptance or demo deployment -- nothing '
                .'is wrong here.',
            ));

            return;
        }

        if (! $production && $isLive) {
            $this->components->warn(OutputFormatter::escape(
                "{$setting} is a LIVE key and this environment is not production. Real cards will be charged "
                .'from here.',
            ));

            return;
        }

        $this->components->info(OutputFormatter::escape("{$setting} matches this environment."));
    }

    /**
     * Keys in the `account` and `license` config that this package does not ship.
     *
     * Both names are this package's settings in the application's config: the hub's prefix, middleware, layout and
     * CSP, and what each tier unlocks. An application file of its own under either name merges with them, and its
     * values then change what the package does, the hub's middleware included. A key the package does not ship is
     * the sign of such a file. Warned, not failed: the hub still answers, and the fix is a rename in the application.
     */
    private function reportForeignKeysInThePackageConfig(Repository $config): void
    {
        foreach (['account', 'license'] as $name) {
            $shipped = require dirname(__DIR__, 3)."/config/{$name}.php";
            $present = $config->get($name);

            if (! is_array($shipped) || ! is_array($present)) {
                continue;
            }

            $foreign = array_values(array_diff(
                array_map(strval(...), array_keys($present)),
                array_map(strval(...), array_keys($shipped)),
            ));

            if ($foreign !== []) {
                $this->components->warn(OutputFormatter::escape("Keys the package does not ship in config('{$name}'): ".implode(', ', $foreign)
                    .". The package reads `{$name}.*` as its own settings, so an application file of that name mixes"
                    .' with them and changes what the package does. Give the application\'s settings another name.'));
            }
        }
    }

    /**
     * Webhook effects that would run inside the provider's request.
     *
     * Each effect is its own queued job, and that is what isolates it: an effect that throws fails its own
     * job and retries on its own. On a connection whose driver is `sync` the job runs inline instead, in the
     * webhook's own request, so a throwing effect stops the effects registered after it and the host event,
     * the provider reads a 500, and `billing.webhooks.tries` does nothing. The connection is
     * `billing.webhooks.connection`, or the application's default when that is null.
     *
     * Warned, not failed: a local or test environment runs `sync` on purpose, and only its operator knows
     * which environment this is.
     */
    private function reportSynchronousWebhookEffects(Repository $config): void
    {
        $connection = $config->get('billing.webhooks.connection') ?? $config->get('queue.default');

        if (! is_string($connection) || $config->get("queue.connections.{$connection}.driver") !== 'sync') {
            return;
        }

        $this->components->warn(OutputFormatter::escape("Webhook effects run on the queue connection '{$connection}', whose driver is sync. "
            ."Each effect then runs inside the provider's request: one that throws stops the effects after it, the "
            .'provider reads a 500, and billing.webhooks.tries does nothing. Point BILLING_WEBHOOK_QUEUE_CONNECTION, '
            .'or the default queue connection, at an asynchronous driver.'));
    }

    /**
     * Two account surfaces at once: the hub is mounted while the notices send their readers to screens of the
     * application's own.
     *
     * An application that binds BillingActionUrls manages billing on screens of its own, as a rule, and the hub then
     * sits beside them at its prefix, open to anyone signed in although nothing links to it: a plan change, a card
     * manager and an immediate cancellation. A warning rather than a failure, because keeping both can be meant.
     */
    private function reportHubBesideScreensOfYourOwn(): void
    {
        if (! Route::has('billing.account.overview')) {
            return;
        }

        if (! $this->bindsActionUrlsOfItsOwn(Container::getInstance()->make(BillingActionUrls::class))) {
            return;
        }

        $this->components->warn(
            'The account hub is mounted at account.prefix while the notices send their readers to screens of your own '
            .'(a BillingActionUrls of yours is bound). If those screens replace the hub, set BILLING_ACCOUNT_ENABLED=false, '
            .'and its routes and screens are not registered; BILLING_ADMIN_ENABLED=false does the same for the admin console.',
        );
    }

    /**
     * Report a schedule that could stop without anybody noticing.
     *
     * The provider schedules `billing:prune` itself while `billing.enabled` is on, so where no entry runs it the
     * schedule was replaced, and records past their retention are kept. Where the entries are there, their
     * heartbeat is what says that one stopped: a command that fails is loud, one that stops running is not, and
     * the provider binds `NullScheduleHeartbeat`, which hears nothing. Warnings rather than failures, because a
     * schedule the application drives from elsewhere is fine and this command cannot see it.
     */
    private function reportScheduledRunsNobodyWatches(): void
    {
        try {
            $events = Container::getInstance()->make(Schedule::class)->events();
        } catch (Throwable $exception) {
            $this->components->warn(OutputFormatter::escape('The scheduler could not be read, so whether billing:prune runs is unknown: '.$exception->getMessage()));

            return;
        }

        $prunes = array_filter($events, static fn (Event $event): bool => str_contains((string) $event->command, 'billing:prune'));

        if ($prunes === []) {
            $this->components->warn(
                'Nothing in the scheduler runs billing:prune, so records past their retention are never deleted. The package '
                .'schedules it while BILLING_ENABLED is on; where the scheduler of the application leaves its entries out, '
                .'schedule the command there.',
            );

            return;
        }

        if ($this->boundHeartbeat() instanceof NullScheduleHeartbeat) {
            $this->components->warn(
                'The scheduled runs of the package report to no monitor: ScheduleHeartbeat is bound to NullScheduleHeartbeat, '
                .'so a run that stops, billing:prune among them, goes unnoticed. Bind the contract to your monitoring.',
            );
        }
    }

    /**
     * The heartbeat the application binds, read as the contract. The binding is the application's to replace, so
     * the doctor asks about the object the container hands out, whichever class that is.
     */
    private function boundHeartbeat(): ScheduleHeartbeat
    {
        return Container::getInstance()->make(ScheduleHeartbeat::class);
    }

    /**
     * A consumer-rights profile is active and no view holds the operator's part of the contract confirmation.
     *
     * The package then sends no confirmation, as before it could, and the confirmation German law asks for on a
     * distance contract is left to the application. A warning rather than a failure, because an application that
     * confirms its contracts itself leaves the view unset on purpose.
     */
    private function reportConsumerContractsNobodyConfirms(Repository $config, WithdrawalGate $withdrawals): void
    {
        $view = $config->get('billing.consumer_rights.contract_confirmation_view');

        if (is_string($view) && trim($view) !== '') {
            return;
        }

        // A profile that names no reading is reported as the failure it is by the check on works above.
        try {
            $enforced = $withdrawals->isEnforced();
        } catch (InvalidBillingConfig) {
            return;
        }

        if (! $enforced) {
            return;
        }

        $this->components->warn(
            'A consumer-rights profile is active and billing.consumer_rights.contract_confirmation_view names no view, '
            .'so the package confirms no subscription contract. Set BILLING_CONTRACT_CONFIRMATION_VIEW to a view with '
            .'your identity and address, the price and the terms, and your withdrawal notice with the model form, or '
            .'confirm each contract yourself before the service begins.',
        );
    }

    /** Whether the application bound a BillingActionUrls of its own in place of the hub's. */
    private function bindsActionUrlsOfItsOwn(BillingActionUrls $urls): bool
    {
        return ! $urls instanceof HubBillingActionUrls;
    }

    /**
     * An installation that raises its own invoices and names no customer on them.
     *
     * The local engine asks {@see BuyerPartyResolver} for the customer's name and address when it raises an
     * invoice, and the shipped default knows nobody. A consumer's invoice can do without them, and a business
     * whose VAT id a register confirmed is still named by that id and its country. A business customer
     * without one is named by nothing, which is not a document a business can file.
     *
     * Warned, not failed: an install that only sells to consumers is right to bind nothing, and only its
     * operator knows which install this is. A provider that issues its own documents names the buyer itself,
     * so the question is only asked where the package raises the invoice.
     */
    private function reportUnnamedBuyers(BillingManager $drivers, BuyerPartyResolver $buyers): void
    {
        try {
            $raisesItsOwnInvoices = ! $drivers->capabilities()->supportsProviderTax;
        } catch (Throwable) {
            // A driver that cannot be built is the credential guard's finding, reported at boot. Guessing here
            // would describe an install this check cannot see.
            return;
        }

        if (! $raisesItsOwnInvoices) {
            return;
        }

        if (! $buyers instanceof NullBuyerPartyResolver) {
            $this->components->info('Invoices the local engine raises name the customer your BuyerPartyResolver returns.');

            return;
        }

        $this->components->warn(
            'Invoices the local engine raises name no customer: no BuyerPartyResolver is bound. A business '
            .'customer is named only by a VAT id a register confirmed. Bind a resolver that returns the '
            .'customer\'s name and address if you invoice businesses.',
        );
    }

    /**
     * Report every owner type in the billing records that a billing notice cannot reach.
     *
     * The shipped notifier sends through Laravel's notification stack. Its mail channel asks the recipient for an
     * address with `routeNotificationFor()` before anything else, and the database channel asks it for its
     * `notifications()`: both come with the `Notifiable` trait. On a model without them every notice fails in its
     * queued job, so a failed payment, a suspension warning or a receipt never arrives, and only the failed jobs say
     * so. A team model often carries no such trait. Where the application has bound notifiers of its own for every
     * kind of notice, delivery is its own decision and this check stays silent.
     *
     * @return bool whether an owner type no notice reaches was found
     */
    private function reportOwnersNoNoticeReaches(Repository $config): bool
    {
        // Asked through get(), which answers what the application has bound at run time. Static analysis types make()
        // from the bindings the package registers, and those are the shipped notifier by definition.
        $container = Container::getInstance();
        $shipped = array_any(
            self::SHIPPED_NOTIFIER_CONTRACTS,
            static fn (string $contract): bool => $container->get($contract) instanceof LaravelDunningNotifier,
        );

        if (! $shipped) {
            return false;
        }

        $channels = $config->get('billing.notifications.channels');
        $database = is_array($channels) && in_array('database', $channels, true);
        $types = [];

        // Both tables are among those the missing-tables check asks for, so the run only gets here with them.
        foreach ([Subscription::resolve(), Order::resolve()] as $model) {
            foreach ($model->newQuery()->distinct()->pluck('owner_type') as $type) {
                if (is_string($type) && $type !== '') {
                    $types[$type] = true;
                }
            }
        }

        $unreachable = [];

        foreach (array_keys($types) as $type) {
            $class = Relation::getMorphedModel($type) ?? $type;

            // A type that names no class is another finding than this one: there is no model to change.
            if (! class_exists($class)) {
                continue;
            }

            if (! method_exists($class, 'routeNotificationFor') || ($database && ! method_exists($class, 'notifications'))) {
                $unreachable[] = $class;
            }
        }

        if ($unreachable === []) {
            return false;
        }

        sort($unreachable);

        $this->components->error(OutputFormatter::escape(
            'No billing notice reaches '.implode(', ', $unreachable).': the model has no routeNotificationFor()'
            .($database ? ' or no notifications() relation' : '').', so every failed payment, suspension warning '
            .'and receipt fails in its queued job. Use Laravel\'s Notifiable on it, or bind notifiers of your '
            .'own that send these notices elsewhere.',
        ));

        return true;
    }

    /**
     * The single place a finding becomes an exit code.
     *
     * Worth a method rather than a repeated ternary: with the expression written out at each exit, adding a
     * sixth check means remembering to widen five of them, and forgetting one is invisible — the command
     * still prints the warning, it just stops counting it.
     */
    private function verdict(bool $failing): int
    {
        return $failing ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Report every work an active consumer-rights profile does not actually cover.
     *
     * The withdrawal gate needs two conditions and reads like it needs one. `billing.consumer_rights.profile`
     * arms it; a **classified archetype** on the work is what gives it something to act on. `ContentGrants`
     * returns on a null type before the profile is ever read, so a work nobody classified is provided with no
     * consent recorded — no exception, no log line, and the same profile refusing the purchase next to it.
     *
     * That is money rather than tidiness: without the recorded double declaration the buyer's withdrawal
     * right does not extinguish, so a refund inside the window is owed rather than granted, and the platform
     * is seller of record.
     *
     * It is reported here rather than refused at runtime because refusing would break every install that set
     * a profile and never classified anything, which is a decision somebody has to make deliberately. What
     * this command can do without making it is leave the gap impossible to miss.
     *
     * Read from `billing.addons`, which is where the `archetype` key is forgotten. A catalog that is not
     * config-driven answers for keys this loop never sees, and the closing line says how many were examined
     * so the silence is never mistaken for a clean bill.
     */
    private function reportWorksTheProfileDoesNotCover(Repository $config, AddonCatalog $catalog, AddonContentMap $works, WithdrawalGate $withdrawals): bool
    {
        // Asked of the gate, so this check reads the switch exactly as checkout does. A profile that names no
        // reading is refused there at the first purchase, and reported here as the failure it will be.
        try {
            $enforced = $withdrawals->isEnforced();
        } catch (InvalidBillingConfig $refused) {
            $this->components->error(OutputFormatter::escape($refused->getMessage()));

            return true;
        }

        if (! $enforced) {
            return false; // no profile, no gate, nothing to be uncovered by
        }

        if (! (bool) $config->get('billing.content_ownership.enabled', false)) {
            return false; // nothing is provided through the grant path, so nothing passes the gate
        }

        if (! $catalog instanceof SuppliesProductArchetypes) {
            $this->components->warn(
                'The consumer-rights profile is set, but the add-on catalog cannot classify anything '
                .'(it does not implement SuppliesProductArchetypes), so the withdrawal gate never fires.'
            );

            return true;
        }

        $addons = $config->get('billing.addons', []);
        $addons = is_array($addons) ? $addons : [];
        $uncovered = [];

        foreach (array_keys($addons) as $key) {
            $key = is_string($key) ? $key : (string) $key;

            if (! $works->contentFor($key) instanceof ContentReference) {
                continue; // not a work — a credit pack has no withdrawal right to extinguish
            }

            if ($catalog instanceof SuppliesBuyerAudiences && $catalog->audienceFor($key) === BuyerAudience::Business) {
                continue; // sold only to businesses — no consumer right arises to extinguish
            }

            if (! $catalog->archetypeFor($key) instanceof TaxArchetype) {
                $uncovered[] = $key;
            }
        }

        if ($uncovered === []) {
            $this->components->info(
                'The consumer-rights profile covers every configured work ('.count($addons).' add-on(s) examined).'
            );

            return false;
        }

        foreach ($uncovered as $key) {
            $this->components->error(OutputFormatter::escape(
                "Add-on '{$key}' hands over a work but carries no archetype, so the consumer-rights profile "
                .'does not gate it: it is provided without a recorded withdrawal consent.'
            ));
        }

        return true;
    }

    /**
     * Name the add-ons the account hub's checkout refuses while a consumer-rights profile is set.
     *
     * The checkout asks every add-on which withdrawal right it carries and refuses one with no answer, because
     * "nobody classified this" and "this needs no declarations" look the same at that point. A work nobody
     * classified is reported above. This names the rest: an add-on that hands over no work and grants no units, and
     * whose archetype leaves the answer open or that has none. It sells nothing through the hub while the profile is
     * set, and a money credit is the usual case.
     */
    private function reportAddonsTheCheckoutRefuses(Repository $config, AddonContentMap $works, WithdrawalGate $withdrawals, WithdrawalTypeResolver $types): bool
    {
        try {
            $enforced = $withdrawals->isEnforced();
        } catch (InvalidBillingConfig) {
            return false; // reported once already, by the check above
        }

        if (! $enforced) {
            return false;
        }

        $addons = $config->get('billing.addons', []);
        $refused = [];

        foreach (array_keys(is_array($addons) ? $addons : []) as $key) {
            $key = is_string($key) ? $key : (string) $key;

            if ($works->contentFor($key) instanceof ContentReference) {
                continue; // a work, which the check above answers for
            }

            if (! $types->forAddon($key) instanceof WithdrawalType) {
                $refused[] = $key;
            }
        }

        foreach ($refused as $key) {
            $this->components->error(OutputFormatter::escape(
                "Add-on '{$key}' hands over no work, grants no units and carries no withdrawal answer, so the hub's "
                .'checkout refuses it while the consumer-rights profile is set. Give it an archetype whose withdrawal '
                ."the profile fixes, 'voucher' for a money credit, or set its buyers to 'business' if only businesses "
                .'buy it.'
            ));
        }

        return $refused !== [];
    }

    /**
     * Report top-ups that are taxed when they are bought while Stripe bills the invoices their credit pays.
     *
     * Under `single_purpose` a top-up is taxed at its purchase. Its credit goes to the customer's balance at Stripe, and
     * Stripe takes a balance off what an invoice asks for after the invoice's tax, so the invoice the credit pays taxes
     * the same money a second time. Taking it off before the tax instead is not open to the package: Stripe's automatic
     * tax accepts no invoice item with a negative amount. Under `multi_purpose`, the default, a top-up is taxed when it
     * is spent, which is the invoice it pays, so Stripe's order is the right one there.
     *
     * Read from `billing.addons`, as the check above reads it.
     */
    private function reportSinglePurposeTopUpsOnStripe(Repository $config, AddonCatalog $catalog, AddonContentMap $works): bool
    {
        if ($config->get('billing.default', 'stripe') !== 'stripe'
            || ! VoucherInstrumentType::fromConfigured($config->get(VoucherInstrumentType::CONFIG_KEY))->taxedAtIssue()) {
            return false;
        }

        $topUps = $this->addonsThatCreditMoney($config, $catalog, $works);

        if ($topUps === []) {
            return false;
        }

        $this->components->error(OutputFormatter::escape(
            VoucherInstrumentType::CONFIG_KEY.' is single_purpose, so a top-up is taxed when it is bought, and Stripe takes '
            .'its credit off an invoice after the invoice\'s tax, so the invoice it pays is taxed again. Add-ons that credit '
            .'money: '.implode(', ', $topUps).'. Use multi_purpose with Stripe, the default, under which a top-up is taxed '
            .'when it is spent.'
        ));

        return true;
    }

    /**
     * The add-ons of `billing.addons` whose purchase lands on the buyer's balance.
     *
     * @return list<string>
     */
    private function addonsThatCreditMoney(Repository $config, AddonCatalog $catalog, AddonContentMap $works): array
    {
        $configured = $config->get('billing.addons', []);
        // A key made of digits is an int key of the array, and an add-on all the same.
        $keys = array_map(strval(...), array_keys(is_array($configured) ? $configured : []));

        return array_values(array_filter($keys, static fn (string $key): bool => CreditTopUpVolume::creditsMoney($catalog, $works, $key)));
    }

    /**
     * Report every rule a declared price change breaks, and a change declared where the provider prices its own invoices.
     *
     * A change that breaks a rule is announced to nobody, so it is named here before the day it was meant to go out. One
     * declared under a driver other than Mollie would never be applied: the provider prices those cycles, and the
     * package announces a change only where it bills the price itself.
     */
    private function reportPriceChanges(Repository $config, DeclaredPriceChanges $priceChanges): bool
    {
        $failing = false;

        foreach ($priceChanges->refusals() as $problems) {
            foreach ($problems as $problem) {
                $this->components->error(OutputFormatter::escape($problem));
            }

            $failing = true;
        }

        if ($priceChanges->all() !== [] && $config->get('billing.default', 'stripe') !== 'mollie') {
            $this->components->error('billing.price_changes.changes declares a price change, and the active driver prices its own '
                .'invoices. The package announces and bills a change only for the cycles it bills itself, with Mollie.');

            $failing = true;
        }

        return $failing;
    }

    /**
     * Report an audience the configuration cannot name, and a consumer-rights profile beside `business_only`.
     *
     * The audience decides whether any consumer rule applies, so a value that names neither audience is reported here
     * before a checkout meets it. Beside `business_only` a profile is obeyed by nothing: the regime stays off, because
     * an application that sells only to businesses has no consumer to protect. Whoever reads the configuration should
     * not have to know which of the two settings wins.
     */
    private function reportAudience(Repository $config): void
    {
        try {
            $audience = CustomerAudience::configured($config);
        } catch (InvalidBillingConfig $invalid) {
            $this->components->error(OutputFormatter::escape($invalid->getMessage()));

            return;
        }

        if ($audience === CustomerAudience::BusinessOnly
            && ! in_array($config->get('billing.consumer_rights.profile'), [null, '', false], true)) {
            $this->components->warn('billing.consumer_rights.profile is set, and billing.audience is business_only, so the '
                .'consumer-rights regime stays off: an application that sells only to businesses has no consumer to protect. '
                .'Unset the profile, or set the audience to business_and_consumer.');
        }

        if ($audience === CustomerAudience::BusinessOnly) {
            return;
        }

        if (! Container::getInstance()->bound(ArrangesAnnualTerms::class)) {
            $this->reportYearsTheEngineRenews($config);

            return;
        }

        // A consumer's year goes on at the tier's monthly price, so a tier sold yearly without one leaves it nothing to go
        // on at, and that year renews as a year. Said here, before the first year ends, rather than in the log after.
        $plans = Container::getInstance()->make(PlanCatalog::class);
        $meters = Container::getInstance()->make(MeterCatalog::class);
        $tiers = $config->get('billing.tiers', []);
        // The package's own engine charges the price a tier shows, a provider the price it holds.
        $engine = $this->boundAnnualTerms() instanceof LocalAnnualTerms;

        foreach (is_array($tiers) ? array_keys($tiers) : [] as $key) {
            // A tier key made of digits is an int key of the array, and a tier all the same.
            $tierKey = (string) $key;

            if (! in_array(BillingInterval::Year, $plans->intervalsFor($tierKey), true)) {
                continue;
            }

            if (($engine ? $plans->planFor($tierKey, BillingInterval::Month) : $plans->providerPriceFor($tierKey, BillingInterval::Month)) === null) {
                $this->components->warn(OutputFormatter::escape("Tier '{$tierKey}' is sold yearly and has no monthly price, so a consumer's year of it "
                    .'renews as a year. Sell it monthly as well under the same key, or set billing.audience to business_only '
                    .'if the application sells only to businesses.'));
            }

            // A subscription with an item beside its tier's is not arranged, since the monthly phase would need a monthly
            // price for every item. A metered component is such an item.
            if (array_filter($meters->forTier($tierKey), static fn (MeteredComponent $component): bool => $component->isBillable()) !== []) {
                $this->components->warn(OutputFormatter::escape("Tier '{$tierKey}' is sold yearly and carries metered components, so a consumer's year "
                    .'of it renews as a year: a subscription with an item beside its tier\'s cannot be arranged to go on '
                    .'monthly. Meter it on a monthly tier, or set billing.audience to business_only if the application sells '
                    .'only to businesses.'));
            }
        }
    }

    /**
     * Under the package's own billing engine with no annual terms bound, name every tier sold yearly: the engine then
     * renews a tier at its own interval, so a consumer's year of it renews as a year, which a consumer cannot be held to
     * by staying silent. Mollie binds the engine's own terms, so this is an application that took them out.
     */
    private function reportYearsTheEngineRenews(Repository $config): void
    {
        if (! $this->boundSubscriptionActions() instanceof LocalSubscriptionActions) {
            return;
        }

        $plans = Container::getInstance()->make(PlanCatalog::class);
        $tiers = $config->get('billing.tiers', []);

        foreach (is_array($tiers) ? array_keys($tiers) : [] as $key) {
            // A tier key made of digits is an int key of the array, and a tier all the same.
            $tierKey = (string) $key;

            if (in_array(BillingInterval::Year, $plans->intervalsFor($tierKey), true)) {
                $this->components->warn(OutputFormatter::escape("Tier '{$tierKey}' is sold yearly, and the package's own billing engine renews a "
                    ."consumer's year of it as a year. Sell it monthly, or set billing.audience to business_only if the "
                    .'application sells only to businesses.'));
            }
        }
    }

    /** The annual terms bound, typed as the contract: each driver binds its own, and the checks above ask which. */
    private function boundAnnualTerms(): ArrangesAnnualTerms
    {
        return Container::getInstance()->make(ArrangesAnnualTerms::class);
    }

    /** The subscription actions bound, typed as the contract: each driver binds its own. */
    private function boundSubscriptionActions(): SubscriptionActions
    {
        return Container::getInstance()->make(SubscriptionActions::class);
    }

    /**
     * Say when an offer only businesses may buy is shown to nobody, because nothing names an owner as a business.
     *
     * A warning rather than a failure: the offer is hidden, which is the safe side, but it is probably not what the
     * configuration was written for.
     */
    private function reportBusinessOffersNobodyIsShown(Repository $config, IdentifiesBusinessBuyers $businesses): void
    {
        if (! $businesses instanceof NoBusinessBuyers) {
            return;
        }

        foreach (['tiers' => 'Tier', 'addons' => 'Add-on'] as $scope => $kind) {
            $offers = $config->get("billing.{$scope}", []);

            foreach (is_array($offers) ? $offers : [] as $key => $offer) {
                if (is_array($offer) && ($offer['buyers'] ?? null) === BuyerAudience::Business->value) {
                    $this->components->warn(OutputFormatter::escape(
                        "{$kind} '{$key}' is sold only to businesses, and the bound NoBusinessBuyers names no owner as "
                        .'one, so the account hub shows it to nobody. The default, DeclaredBusinessBuyers, reads what '
                        .'customers declared.'
                    ));
                }
            }
        }
    }

    /**
     * Report the seller details an XRechnung needs that the configuration does not give.
     *
     * The default EInvoice writes XRechnung, whose German rules refuse a document without a seller contact (a contact
     * point, a telephone number and an email address) or without payment instructions. The writer leaves out what is
     * not configured rather than invent it, so the gap would show only at the recipient's validator. A warning, not a
     * failure: an install that sends no XRechnung needs none of it.
     */
    private function reportXRechnungSellerGaps(Repository $config, EInvoice $einvoice): void
    {
        if (! $einvoice instanceof XRechnungInvoice) {
            return;
        }

        $company = $config->get('billing.company');
        $company = is_array($company) ? $company : [];

        $missing = array_values(array_filter(
            ['contact_name', 'contact_phone', 'contact_email', 'iban'],
            static fn (string $key): bool => ! is_string($company[$key] ?? null) || $company[$key] === '',
        ));

        if ($missing !== []) {
            $this->components->warn(OutputFormatter::escape(
                'An XRechnung needs billing.company.'.implode(', billing.company.', $missing).': without them the documents '
                .'the default EInvoice writes miss the seller contact or the payment instructions the German rules require.'
            ));
        }
    }

    /**
     * Report a seller that a number is missing for: one it is registered for tax with, or one that identifies it.
     *
     * A German invoice states the VAT identifier or the tax number of its seller (§ 14 (4) no. 2 UStG), and EN 16931
     * asks for one of them on an e-invoice in category S, Z, E or AE. Without a VAT identifier no e-invoice identifies
     * its seller either, unless the registration number (BT-30) or another identifier (BT-29) is set (BR-CO-26). With
     * one, only a document outside the scope of VAT is short of it, since such a document names no VAT identifier: a
     * late fee, default interest, a sale outside the EU and the sale of a multi-purpose voucher are documented that way
     * (category O).
     *
     * An install counts as one that issues invoices where it names its company: the shipped configuration names none,
     * and payments alone issue no invoice. The package invents no number, so a gap would show only at the recipient.
     * A warning, not a failure: the documents are issued either way.
     */
    private function reportSellerNumberGaps(Repository $config, bool $paymentsOnly, AddonCatalog $catalog, AddonContentMap $works): void
    {
        $company = $config->get('billing.company');
        $company = is_array($company) ? $company : [];

        $has = static fn (string $key): bool => is_string($company[$key] ?? null) && $company[$key] !== '';
        $issuesInvoices = $has('name') && ! $paymentsOnly;

        if ($issuesInvoices && ! $has('vat_id') && ! $has('tax_number')) {
            $this->components->warn(OutputFormatter::escape(
                'billing.company names neither a VAT id nor a tax number. Set billing.company.vat_id or billing.company.tax_number: '
                .'an invoice states one of the two (§ 14 (4) no. 2 UStG), and an e-invoice asks for one where it charges VAT, '
                .'is exempt from it or reverses the charge (EN 16931 BR-S-02, BR-Z-02, BR-E-02, BR-AE-02).'
            ));
        }

        if ($has('registration_number') || $has('identifier')) {
            return;
        }

        if ($issuesInvoices && ! $has('vat_id')) {
            $this->components->warn(OutputFormatter::escape(
                'billing.company names no VAT id, so nothing identifies the seller on any e-invoice. Set '
                .'billing.company.registration_number or billing.company.identifier: a tax number does not count (EN 16931 BR-CO-26).'
            ));

            return;
        }

        $afterDays = $config->get('billing.dunning_interest.after_days');

        $causes = array_keys(array_filter([
            'a late fee' => array_any(new ConfigDunningLadder($config)->levels(), static fn (DunningLevel $level): bool => $level->hasFee()),
            'default interest' => is_numeric($afterDays) && (int) $afterDays >= 0,
            // Only where the package computes the tax itself is a sale outside the EU documented outside its scope.
            'a sale outside the EU' => $config->get('billing.tax') === 'eu_oss',
            // A voucher that is taxed when it is spent is sold outside the scope of VAT.
            'the sale of a multi-purpose voucher' => ! VoucherInstrumentType::fromConfigured($config->get(VoucherInstrumentType::CONFIG_KEY))->taxedAtIssue()
                && $this->addonsThatCreditMoney($config, $catalog, $works) !== [],
        ]));

        if ($causes !== []) {
            $this->components->warn(OutputFormatter::escape(
                'This install can issue e-invoices outside the scope of VAT (for '.implode(', ', $causes).'), which name no '
                .'VAT id. Set billing.company.registration_number or billing.company.identifier: without one of the two, '
                .'nothing identifies the seller on them (EN 16931 BR-CO-26).'
            ));
        }
    }

    /**
     * Report the jurisdiction readings an install inherited without choosing them.
     *
     * There are two ways to make this package answer for a jurisdiction, and they do not talk to each other.
     * One is `billing.tax_profile`. The other is binding your own implementation of a contract in the
     * container. Set the first and forget the second and the install is a hybrid: a foreign profile deciding
     * some questions while the shipped country's reading decides the rest — a valid-looking object with two
     * jurisdictions inside it, and nothing anywhere saying so.
     *
     * That is the failure this reports. Not "you must replace these" — the extension path is deliberately
     * the developer's, and inheriting a reading can be a perfectly deliberate choice. The failure is
     * inheriting one without knowing, because a silent hybrid produces documents that are wrong in a way
     * only a specialist reads.
     *
     * Phrased against the shipped default rather than against a country name, so it keeps working when
     * another profile ships: the question is whether a binding is still the one that came in the box while
     * the profile is not.
     */
    private function reportProfileInheritance(): void
    {
        // Read from the resolved profile, never from the config string. `billing.tax_profile` only accepts a
        // key the package ships — an unknown one is refused outright — so a foreign jurisdiction never arrives
        // that way. It arrives as a container binding of `JurisdictionProfile`, which takes precedence over
        // the config entirely. A check written against the string would have been watching a door nobody uses.
        $profile = $this->laravel->make(CheckpointRegistry::class)->profile();

        if (! $profile instanceof JurisdictionProfile || $profile->key() === self::SHIPPED_PROFILE) {
            return;
        }

        $active = $profile->key();

        $inherited = $this->inheritedReadings();

        if ($inherited === []) {
            return;
        }

        // A warning, not an error. The package cannot know that a reading is wrong for a jurisdiction — only
        // that nobody said it was right. Failing the command here would make an honest, deliberate reuse
        // indistinguishable from an oversight, and an operator who cannot silence a check learns to ignore it.
        $this->components->warn(OutputFormatter::escape(
            "The [{$active}] jurisdiction profile is active, but ".count($inherited).' reading(s) are still the '
            .'shipped ['.self::SHIPPED_PROFILE.'] ones. A profile that answers some questions and not others '
            .'is a hybrid, and nothing on a document says which half decided it.'
        ));

        // One per line rather than folded into the sentence above. The console component wraps a long line at
        // the terminal width, and a name broken across a wrap is a name an operator cannot search for — which
        // is the first thing anyone does with a list like this. Found the hard way: the assertion for the
        // headline passed while the assertion for the names failed, from the same single message.
        foreach ($inherited as $reading) {
            $this->line(OutputFormatter::escape("  - {$reading}"));
        }

        $this->components->info('Bind your own for each, or confirm it is right for your jurisdiction.');
    }

    /**
     * Which shipped readings are still bound, by short contract name.
     *
     * Its own method with a declared return type on purpose. Resolved inline, static analysis follows the
     * service provider's bindings and concludes the comparison is always true — which is correct for a
     * DEFAULT container and wrong for the only container that matters here, the one a consumer has rebound.
     * The boundary is where that difference belongs: the caller reasons about a list, and what the container
     * actually returns is a runtime question.
     *
     * @return list<string>
     */
    private function inheritedReadings(): array
    {
        $inherited = [];

        foreach (self::PROFILE_READINGS as $contract => $shipped) {
            if ($this->laravel->make($contract)::class === $shipped) {
                $inherited[] = class_basename($contract);
            }
        }

        return $inherited;
    }

    /**
     * The tables this command reads that the database does not have.
     *
     * Before the first `migrate` none of them exists. A check that queries a missing table ends the run on a
     * query exception: the checks behind it never speak, and the output names a table where it should name
     * the step that was skipped.
     *
     * In payments-only mode the tables are the two the mode creates ({@see PaymentsModeSchema}).
     *
     * @return bool whether a table is missing
     */
    private function reportMissingTables(bool $paymentsOnly): bool
    {
        $missing = [];

        if ($paymentsOnly) {
            $missing = array_values(array_filter(PaymentsModeSchema::TABLES, static fn (string $table): bool => ! TableLookup::exists($table, BillingConnection::name())));
        } else {
            foreach ([Order::resolve(), MerchantCharge::resolve(), ExchangeRateRecord::resolve(), Subscription::resolve()] as $model) {
                if (! TableLookup::exists($model->getTable(), $model->getConnectionName())) {
                    $missing[] = $model->getTable();
                }
            }
        }

        if ($missing === []) {
            return false;
        }

        $this->components->error(OutputFormatter::escape(
            'The database has no '.implode(', ', $missing).'. Run `php artisan migrate` first; the checks that '
            .'read the billing tables were skipped.'
        ));

        return true;
    }

    /**
     * A host key type that names none of the three.
     *
     * The migrations read such a value as `int` rather than refusing it, so that a mistyped setting cannot stop
     * them halfway. Comparing what they fell back to with the columns finds integers on both sides, so the value
     * as written is the finding: `UUID` or `guid` builds integer keys under an application keyed by UUIDs, and
     * the first write fails naming a column and no setting.
     *
     * @return bool whether the setting names no key type
     */
    private function reportUnrecognizedHostKeyType(): bool
    {
        $unrecognized = BillingSchema::unrecognizedHostKeyType();

        if ($unrecognized === null) {
            return false;
        }

        $this->components->error(OutputFormatter::escape(
            "billing.schema.host_key_type is '{$unrecognized}', which is none of int, uuid or ulid, so the "
            .'migrations read it as int. Name the key type your models use, spelled in lowercase.'
        ));

        return true;
    }

    /**
     * The configured host key type against what the tables actually hold.
     *
     * `billing.schema.host_key_type` is read when a table is created. Turning it on afterwards therefore
     * changes nothing about tables that already exist, and the two disagree silently until the next write
     * to one of them fails — at which point the error names a bigint column and says nothing about a
     * setting. This is where that costs a line of output instead of an afternoon.
     *
     * Read from the database rather than from the migration: the column type is precisely the thing nobody
     * had looked at.
     */
    private function reportHostKeyTypeMismatch(): bool
    {
        $configured = BillingSchema::hostKeyType();

        if (! TableLookup::exists('billing_subscriptions', BillingConnection::name())) {
            return false;
        }

        $actual = strtolower(BillingConnection::connection()->getSchemaBuilder()->getColumnType(TableLookup::qualified('billing_subscriptions', BillingConnection::name()), 'owner_id'));
        $isInteger = str_contains($actual, 'int');

        if (($configured === 'int') === $isInteger) {
            return false;
        }

        $this->components->error(OutputFormatter::escape(
            "billing.schema.host_key_type is '{$configured}', but billing_subscriptions.owner_id is "
            ."'{$actual}'. The setting is read when a table is created, so changing it later does not "
            .'alter tables that already exist. Every write keyed to one of your models will fail until the '
            .'columns are migrated to match — this is a data migration, not a setting change.'
        ));

        return true;
    }

    /**
     * A PostgreSQL session whose time zone is not UTC.
     *
     * The package keeps its moments there as `timestamptz` and writes each with its offset, but a moment a query binds,
     * `where('ends_at', '<', $now->utc())`, goes out without one, and PostgreSQL reads it in the session's zone. In
     * any other zone every such comparison is off by the difference: a sweep that expires a subscription early, a usage
     * event counted in the period before. The connection's `timezone` setting is the remedy.
     *
     * The zone is read by its offset in January and in July, so every name of UTC passes and a zone that keeps
     * summer time does not, Europe/London included, which is UTC in winter.
     */
    private function reportSessionTimeZone(): bool
    {
        $connection = BillingConnection::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            return false;
        }

        try {
            $session = (array) $connection->selectOne(
                "select current_setting('TimeZone') as zone, "
                ."extract(timezone from timestamptz '2026-01-15 12:00:00+00') as winter, "
                ."extract(timezone from timestamptz '2026-07-15 12:00:00+00') as summer",
            );
        } catch (Throwable) {
            // A connection that does not answer is what the checks reading a table report.
            return false;
        }

        if ($this->offsetOf($session['winter'] ?? null) === 0.0 && $this->offsetOf($session['summer'] ?? null) === 0.0) {
            return false;
        }

        $zone = is_string($session['zone'] ?? null) ? $session['zone'] : 'not UTC';

        $this->components->error(OutputFormatter::escape(
            "The database session runs in the time zone '{$zone}'. The package compares its moments in UTC, and "
            ."PostgreSQL reads a moment a query binds in the session's zone, so every such comparison is off by the "
            ."difference. Set 'timezone' => 'UTC' on the connection in config/database.php."
        ));

        return true;
    }

    /**
     * An offset the server reported, in seconds, and none for anything that is not a number.
     *
     * @param  mixed  $seconds  a column of the row the query returned, as the driver hands it over
     */
    private function offsetOf(mixed $seconds): float
    {
        return is_numeric($seconds) ? (float) $seconds : 0.0;
    }

    /**
     * Report paid sales whose merchant share failed to move.
     *
     * The buyer has paid and the merchant has not been. No webhook ever arrives for a transfer that was never
     * created, so without this line the only trace is a row nobody reads, and the merchant is the one who finds
     * out, much later, by asking where their money went.
     *
     * @return bool whether any was found
     */
    private function reportUnmovedMerchantShares(UnmovedMerchantShares $shares): bool
    {
        $unmoved = $shares->count();

        if ($unmoved === 0) {
            return false;
        }

        $this->components->error(OutputFormatter::escape(
            "{$unmoved} routed sale(s) were paid for and the merchant's share never moved. Fix the cause, then run "
            .'billing:marketplace:retry-transfers. It retries under the key the sale used, so a provider that kept '
            .'the failed answer can replay it for a while (Stripe: 24 hours) before a retry goes through.'
        ));

        return true;
    }

    /**
     * Report cycles that were claimed and never collected.
     *
     * The local engine claims a due cycle by committing its order before it calls the provider — the claim
     * has to survive the call, or a second run bills the same cycle twice. The cost of that ordering is a
     * window: a process that dies between the claim and the charge leaves an order in `processing` with no
     * payment behind it.
     *
     * Nothing recovers from that on its own, and each reason alone would be survivable. The claim makes the
     * cycle look taken, so the next tick skips the subscriber. No payment was created, so the provider will
     * never send a webhook to reconcile against. And until this check existed, `processing` was written in
     * one place and read in none — the whole of `src` mentioned it exactly once, on the line that sets it.
     *
     * Together they mean a subscriber is silently never billed, and the only trace is a row nobody queries.
     * That is the most expensive failure a LOCAL-engine driver has: under Stripe a gap means the provider
     * handles it; here it means nobody does.
     *
     * This reports rather than repairs, and that is deliberate. Retaking the claim is not obviously safe —
     * the process may have died after the provider was called and before the reference was written, and a
     * retry would then charge a second time. That decision is open; being able to see the state is not a
     * decision, and it is what was missing.
     *
     * ## Two shapes, and the `payment_reference` is what tells them apart
     *
     * The filter below is `whereNull('payment_reference')`, and it is narrow on purpose: a processing order
     * that has one is a charge in flight, which is now an ordinary state rather than a fault. A bank debit
     * is accepted at once and settles days later, so the cycle is held open until the provider says which
     * way it went.
     *
     * But a held cycle whose webhook never arrives is stuck just as badly, and it would fall outside this
     * query entirely. So it gets its own check with its own advice — the two situations are not the same
     * problem and must not be reported as one: for a claim with no payment nobody has been charged, while
     * for a held one somebody's money may already be moving, and telling an operator to "retry" is right
     * for the first and dangerous for the second.
     *
     * @return bool whether any stranded order was found
     */
    private function reportStrandedOrders(): bool
    {
        // The model's own scope, which `billing:release-claim` refuses to act outside of. Inlining the three
        // conditions here again is how the diagnostic and the action drift apart while both look right.
        $stranded = Order::model()::query()->abandonedClaims()->count();

        if ($stranded === 0) {
            return $this->reportHeldOrders();
        }

        $this->components->error(OutputFormatter::escape(
            "{$stranded} billing order(s) have been claimed for more than ".self::STRANDED_ORDER_HOURS
            .' hours without a payment. The cycle they claimed will not be retried, and no webhook will '
            .'arrive for them because no payment was ever created — those subscribers are not being '
            .'billed. Inspect them before deciding: a retry is only safe where the provider was never '
            .'called.'
        ));

        $this->reportHeldOrders();

        return true;
    }

    /**
     * Report cycles whose charge was accepted and has not been heard about since.
     *
     * The sibling of the check above, and deliberately a separate one. A held order carries a payment
     * reference, so it falls outside that query — and it is not the same problem. There, no payment exists
     * and nobody has been charged; here, somebody's money may already be moving. Telling an operator to
     * "retry" is right for the first and dangerous for the second, so the two never share a message.
     *
     * A charge in flight is ordinary and is not reported. What is reported is one that has been in flight
     * far longer than any real settlement takes: a lost webhook delivery, a signature that failed
     * verification, an effect job that exhausted its retries, or a provider status the mapper does not
     * translate. The cycle then sits open with the credit spent and the period never advanced, which is
     * exactly the silence this command exists to break.
     *
     * @return bool whether any held order was found
     */
    private function reportHeldOrders(): bool
    {
        $held = Order::model()::query()
            ->where('status', OrderStatus::Processing)
            ->whereNotNull('payment_reference')
            ->where('updated_at', '<', Carbon::now()->subDays(self::HELD_ORDER_DAYS))
            ->count();

        if ($held === 0) {
            return false;
        }

        $this->components->error(OutputFormatter::escape(
            "{$held} billing order(s) have been waiting on a payment for more than ".self::HELD_ORDER_DAYS
            .' days. A charge that long in flight has almost certainly been settled or refused at the '
            .'provider without this application hearing about it — a lost delivery, a failed signature, or '
            .'an effect job that ran out of retries. Do NOT charge again: look the payment up at the '
            .'provider first, because the money may already have moved. Where the package bills the cycles itself, '
            .'`php artisan billing:cycles:reconcile` reads each such payment back and records where it stands.'
        ));

        return true;
    }

    /**
     * Report how old the configured rate table is, and say so loudly once it is past its allowed age.
     *
     * A rate is a property of a country at a moment, and countries move theirs. A table with no expiry goes
     * on answering with the confidence of the day it was written, and the symptom is an invoice that is
     * merely wrong rather than one that errors. This is a diagnostic rather than a boot guard on purpose:
     * refusing to boot because a table aged would take an application down over something that is still
     * mostly right, which is the wrong trade for a number nobody can repair at 3 a.m.
     *
     * @return bool whether the table is past its allowed age
     */
    private function reportRateTableAge(Repository $config): bool
    {
        [$source, $validFrom] = $this->answeringRateTable($config);

        $maxAge = $config->get('billing.tax_matrix.max_age_days', self::RATE_TABLE_MAX_AGE_DAYS);
        $maxAge = is_int($maxAge) ? $maxAge : self::RATE_TABLE_MAX_AGE_DAYS;

        $age = (int) Carbon::parse($validFrom)->diffInDays(Carbon::now(), absolute: false);

        if ($age > $maxAge) {
            $this->components->error(OutputFormatter::escape(
                "The {$source} tax rate table is {$age} days old (limit {$maxAge}). Rates move; verify it "
                .'against the current published rates and refresh its date.'
            ));

            return true;
        }

        $this->components->info(OutputFormatter::escape("The {$source} tax rate table is {$age} days old (limit {$maxAge})."));

        return false;
    }

    /**
     * Which rate table would actually answer a sale, and the day it was last known good.
     *
     * The point of asking it this way: a check that read only the configured table would return in silence
     * when there is none — which is the default. The one installation that runs entirely on the package's own
     * shipped rates would be the one installation the age check never spoke about, and a shipped rate can
     * drift by two points for a year before anybody notices.
     *
     * Silence about age is the failure. There is always a table answering, so there is always an age to
     * report, and this returns the age of the table that would really be used rather than of the one a
     * reader might assume.
     *
     * @return array{string, string} [what it is, the date it was last known good]
     */
    private function answeringRateTable(Repository $config): array
    {
        // The date comes from the table the factory actually built, not from a second reading of the
        // settings it was built from. Those two agreed — but only because this method reproduced the
        // factory's precedence by hand, in another file, where a third source added there would never
        // arrive here. The failure that produces is the one this command exists to prevent: an operator
        // told the age of a table that is not the one being calculated with.
        //
        // Only the label is still derived here, because a matrix does not carry where it came from and
        // giving it one would put a diagnostic's vocabulary into the calculation path.
        $answering = Container::getInstance()->make(TaxCalculatorFactory::class)->answeringRateMatrix();

        if ($answering instanceof TaxRateMatrix) {
            $matrix = $config->get('billing.tax_matrix');
            $profile = $this->profiles->profile();

            $label = is_array($matrix) && is_string($matrix['valid_from'] ?? null)
                ? 'configured'
                : ($profile instanceof SuppliesTaxRates ? "profile ({$profile->key()})" : 'loaded');

            return [$label, $answering->validFromDate()];
        }

        // Null means no configured table and no profile supplying one, so the shipped snapshot answers —
        // and it now reports the date from the same file the money path prices from, rather than from a
        // constant beside it. The age and the numbers were two facts held apart; the date was the half that
        // could go wrong, and a table whose stated age is wrong answers the staleness question
        // confidently and incorrectly.
        return ['shipped', ShippedTaxRates::shipped()->checkedOn()];
    }

    /**
     * Report how old the union membership answering this install is.
     *
     * `DefinesUnionMembership` asks a profile for the day its membership was known correct, and until now
     * nothing ever asked — the method was a promise with no reader, which reads exactly like a promise being
     * kept. The shipped list had no date at all, so an operator running entirely on it could not answer "how
     * old is this" from anything but the git log.
     *
     * Reported, never failed. Membership changes about once a decade, so any age limit worth setting would
     * be red for years at a time, and a check that is always red is a check nobody reads on the day it
     * finally means something. The rate table is the opposite case and is treated the opposite way.
     */
    private function reportUnionMembershipAge(): void
    {
        $profile = $this->profiles->profile();

        // The profile answers before the shipped list does, so its date is the one describing what is really
        // in use. Reporting the shipped date under a foreign profile would state the age of a list that
        // decides nothing here.
        [$source, $validFrom] = $profile instanceof DefinesUnionMembership
            ? ["profile ({$profile->key()})", $profile->unionMembersValidFrom()->toDateString()]
            : ['shipped', UnionMembership::MEMBERS_CHECKED_ON];

        $age = (int) Carbon::parse($validFrom)->diffInDays(Carbon::now(), absolute: false);

        $this->components->info(OutputFormatter::escape("The {$source} union membership was last checked {$age} days ago."));
    }

    /**
     * Report how old the imported exchange-rate series is, per configured currency.
     *
     * ## The failure this ends
     *
     * The import runs daily. When a publisher is down for one currency the command reports it, skips that
     * currency, and returns success anyway — there is no error accumulator and the schedule entry has no
     * failure hook. Every exit-code monitor therefore sees green while a series stops growing.
     *
     * Nothing read the newest `rate_date` anywhere in the package, so the first visible effect was an invoice
     * that could not be issued: the lookup walks forward at most `FORWARD_LIMIT_DAYS`, and past that it finds
     * no row and refuses the document. A warning that arrives then is not a warning, it is the incident.
     *
     * ## Why the limit is not the forward window
     *
     * 14 days is where it breaks. Reporting at the breaking point is the same as not reporting, so the
     * configured limit defaults well under it — three days is two missed daily imports plus a weekend. The
     * forward window is still the ceiling: a limit set above it would let the doctor stay green while the
     * money path is already refusing documents, so the effective limit is the lower of the two.
     *
     * Silent when the store is switched off: a single-currency install imports nothing and has nothing to age.
     */
    private function reportExchangeRateSeriesAge(Repository $config): bool
    {
        if (! (bool) $config->get('billing.tax_exchange_rates.enabled', false)) {
            return false;
        }

        $currencies = $config->get('billing.tax_exchange_rates.currencies', []);
        $currencies = is_array($currencies) ? array_values(array_filter($currencies, is_string(...))) : [];

        if ($currencies === []) {
            return false;
        }

        $configured = $config->get('billing.tax_exchange_rates.max_age_days', self::RATE_SERIES_MAX_AGE_DAYS);
        $limit = min(
            is_int($configured) && $configured > 0 ? $configured : self::RATE_SERIES_MAX_AGE_DAYS,
            DatabaseExchangeRateSource::FORWARD_LIMIT_DAYS,
        );

        $failing = false;

        foreach ($currencies as $currency) {
            // Matched on the to side, which is the direction the config documents: the key lists the
            // currencies money is received in, and rates are stored as the publisher writes them — euro to
            // each of these — never turned around.
            $newest = ExchangeRateRecord::model()::query()->where('to_currency', $currency)->max('rate_date');

            if (! is_string($newest) && ! $newest instanceof DateTimeInterface) {
                $this->components->error(OutputFormatter::escape(
                    "No exchange rates have ever been imported for {$currency}. Run "
                    .'billing:exchange-rates:import — until a series exists, every conversion into this '
                    .'currency is refused rather than answered.'
                ));

                $failing = true;

                continue;
            }

            $age = (int) Carbon::parse($newest)->diffInDays(Carbon::now(), absolute: false);

            if ($age > $limit) {
                $this->components->error(OutputFormatter::escape(
                    "The {$currency} exchange-rate series is {$age} days old (limit {$limit}). The import is "
                    .'not keeping it current; past '.DatabaseExchangeRateSource::FORWARD_LIMIT_DAYS
                    .' days the lookup finds no row and a document cannot be issued.'
                ));

                $failing = true;

                continue;
            }

            $this->components->info(OutputFormatter::escape("The {$currency} exchange-rate series is {$age} days old (limit {$limit})."));
        }

        return $failing;
    }

    /**
     * Report how old the distance-sale threshold answering this install is.
     *
     * The fourth dated jurisdiction fact, and the one left out. Three of the four `*ValidFrom()` promises had
     * a reader; this one had none anywhere in the tree, while its own contract said the date exists "so its
     * age can be reported rather than assumed". An operator seeing the rate table's age and the union
     * membership's age reasonably concludes the dated facts are being watched — and this one was not.
     *
     * Reported, never failed, and with no shipped fallback: this package ships no limit of its own, so with
     * no profile supplying one there is genuinely no age to state. Whether a two-year-old date is a problem
     * depends on whether a legislator moved the number in the meantime, which the package cannot know.
     */
    private function reportDistanceSaleThresholdAge(DistanceSaleThresholdMonitor $monitor): void
    {
        $validFrom = $monitor->thresholdValidFrom();

        if (! $validFrom instanceof CarbonInterface) {
            $this->components->info('No profile supplies a distance-sale threshold, so there is no age to report (source: none).');

            return;
        }

        $age = (int) Carbon::parse($validFrom)->diffInDays(Carbon::now(), absolute: false);
        $source = $this->profiles->profile()?->key() ?? 'none';

        $this->components->info(OutputFormatter::escape("The profile ({$source}) distance-sale threshold was last checked {$age} days ago."));
    }

    /**
     * Whether a tier or an add-on shows a price other than the one Stripe charges.
     *
     * The checkout charges the Stripe price a `provider_price` names, while a price page and the contract
     * confirmation show `price_display`, which the catalog allows to be absent or stale. Shown to a consumer, the
     * price has to be the one charged: the total price before the order (§ 312j Abs. 2 BGB) and a confirmation
     * that states the contract as it was made (§ 312f BGB). So every Stripe price the catalog names is read, and an
     * amount or a currency that differs from `price_display` is an error, as is a tier whose interval differs from
     * the one Stripe bills in. A missing `price_display` is a warning: the catalog allows it, and nothing wrong is
     * shown. A price Stripe does not know is an error, because the checkout cannot charge it either; a price Stripe
     * could not be asked about is a warning, as with the endpoints.
     *
     * Only a price with one unit amount is compared. A price in tiers or in fractions of a cent has no single
     * amount to hold the display against, and is named instead. The unit amount is compared as it stands. Where
     * Stripe adds the tax on top of it, a consumer pays more than that amount, and the price a consumer is shown
     * has to include the tax; so an exclusive tax behavior is named while a consumer-rights profile is active and
     * the offer is not sold only to businesses.
     */
    private function reportPricesStripeChargesOtherwise(Repository $config, StripeClient $stripe, TierCatalog $tiers, PlanCatalog $plans, AddonCatalog $addons, WithdrawalGate $withdrawals): bool
    {
        if ($config->get('billing.default', 'stripe') !== 'stripe') {
            return false;
        }

        $failing = false;
        $agreeing = 0;
        // A profile that names no reading is reported as the failure it is by the check on works. The prices are
        // compared all the same, without the note on a tax added on top, which only an active profile asks for.
        try {
            $consumers = $withdrawals->isEnforced();
        } catch (InvalidBillingConfig) {
            $consumers = false;
        }

        foreach ($tiers->all() as $identity) {
            // The identity carries the key as a string; the array holds a key made of digits as an int.
            $key = $identity->key;
            $toConsumers = $consumers && KeyedConfig::setting($config, 'billing.tiers', $key, 'buyers') !== BuyerAudience::Business->value;

            // The tier at its default interval first, as before, then at each further interval it is sold at.
            foreach ([null, ...array_slice($plans->intervalsFor($key), 1)] as $interval) {
                $priceId = $plans->providerPriceFor($key, $interval);

                if ($priceId === null) {
                    continue;
                }

                $plan = $plans->planFor($key, $interval);
                $subject = $interval instanceof BillingInterval ? "tier '{$key}' at {$interval->value}" : "tier '{$key}'";
                $verdict = $this->stripePriceVerdict($stripe, $subject, $priceId, $plan?->amount, $plan?->interval, $toConsumers);
                $failing = $verdict === 'differs' || $failing;
                $agreeing += $verdict === 'agrees' ? 1 : 0;
            }
        }

        foreach ($addons->all() as $key) {
            $priceId = $addons->providerPriceFor($key);

            if ($priceId === null) {
                continue;
            }

            $toConsumers = $consumers && KeyedConfig::setting($config, 'billing.addons', $key, 'buyers') !== BuyerAudience::Business->value;
            $verdict = $this->stripePriceVerdict($stripe, "add-on '{$key}'", $priceId, $addons->priceFor($key), null, $toConsumers);
            $failing = $verdict === 'differs' || $failing;
            $agreeing += $verdict === 'agrees' ? 1 : 0;
        }

        if ($agreeing > 0) {
            $this->components->info(OutputFormatter::escape("The displayed price of {$agreeing} tier(s) and add-on(s) is the price Stripe charges."));
        }

        return $failing;
    }

    /**
     * What the Stripe price behind one tier or add-on says against the price it shows, printed as it is found.
     *
     * @return 'agrees'|'differs'|'unchecked'
     */
    private function stripePriceVerdict(StripeClient $stripe, string $subject, string $priceId, ?Money $shown, ?BillingInterval $interval, bool $toConsumers): string
    {
        try {
            $price = $stripe->prices->retrieve($priceId);
        } catch (RateLimitException $e) {
            // The SDK makes a 429 a kind of InvalidRequestException, and it says nothing about the price.
            $this->components->warn(OutputFormatter::escape("Could not read the Stripe price {$priceId} of {$subject}: {$e->getMessage()}"));

            return 'unchecked';
        } catch (InvalidRequestException $e) {
            if ($e->getStripeCode() !== 'resource_missing') {
                $this->components->warn(OutputFormatter::escape("Could not read the Stripe price {$priceId} of {$subject}: {$e->getMessage()}"));

                return 'unchecked';
            }

            $this->components->error(OutputFormatter::escape(ucfirst($subject)." names {$priceId}, which Stripe does not know, so the checkout cannot charge it."));

            return 'differs';
        } catch (Throwable $e) {
            $this->components->warn(OutputFormatter::escape("Could not read the Stripe price {$priceId} of {$subject}: {$e->getMessage()}"));

            return 'unchecked';
        }

        if (! is_int($price->unit_amount)) {
            $this->components->warn(OutputFormatter::escape("Stripe prices {$priceId} of {$subject} in tiers or in fractions of a cent, so its displayed price is not compared."));

            return 'unchecked';
        }

        $charged = Money::of($price->unit_amount, strtoupper($price->currency));

        if (! $shown instanceof Money) {
            $this->components->warn(OutputFormatter::escape(ucfirst($subject)." shows no price, and Stripe charges {$charged->format()} for {$priceId}."));

            return 'unchecked';
        }

        if (! $shown->equals($charged)) {
            $this->components->error(OutputFormatter::escape(ucfirst($subject)." shows {$shown->format()}, and Stripe charges {$charged->format()} for {$priceId}."));

            return 'differs';
        }

        if ($interval instanceof BillingInterval) {
            $recurring = $price->recurring;

            if (! $recurring instanceof StripeObject) {
                $this->components->error(OutputFormatter::escape(ucfirst($subject)." is shown as billed every {$interval->value}, and Stripe charges {$priceId} once."));

                return 'differs';
            }

            $billed = $recurring->interval_count === 1 ? $recurring->interval : "{$recurring->interval_count} {$recurring->interval}s";

            if ($billed !== $interval->value) {
                $this->components->error(OutputFormatter::escape(ucfirst($subject)." is shown as billed every {$interval->value}, and Stripe bills {$priceId} every {$billed}."));

                return 'differs';
            }
        }

        if ($toConsumers && $price->tax_behavior === 'exclusive') {
            $this->components->warn(OutputFormatter::escape("Stripe adds the tax on top of {$priceId}, so a consumer pays more than the {$shown->format()} {$subject} shows."));

            return 'unchecked';
        }

        return 'agrees';
    }

    /** The version the package pins, honoring an app override, else the tested default. */
    private function pinnedVersion(Repository $config): string
    {
        $version = $config->get('billing.stripe.api_version');

        return is_string($version) && $version !== '' ? $version : StripeServiceProvider::STRIPE_API_VERSION;
    }
}
