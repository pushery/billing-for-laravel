<?php

declare(strict_types=1);

use Pushery\Billing\DirectDebit\GermanSepaMandate;
use Pushery\Billing\Support\EnvSwitch;

// Billing ≠ licensing. This file is billing — your end customers' subscriptions, invoices and payments.
// The separate config/license.php is licensing — the tiers/entitlements that govern what an owner may do in
// the app. They are orthogonal on purpose: neither ever blocks a public/marketing surface, and billing code
// never reads config('license.*') — the single sanctioned bridge is the
// License contract's ConfigLicense binding. Keep pricing here; keep entitlements in license.php.

return [

    /*
    |--------------------------------------------------------------------------
    | Master switch
    |--------------------------------------------------------------------------
    |
    | When disabled, the BillingManager resolves the NullDriver — a clean no-op
    | facade so a clone without billing boots and schedules without errors. The
    | account routes and CSP gating key off this too, so a disabled install
    | exposes no billing surface at all.
    |
    */

    'enabled' => EnvSwitch::read(env('BILLING_ENABLED'), true, 'BILLING_ENABLED'),

    /*
    |--------------------------------------------------------------------------
    | Mode
    |--------------------------------------------------------------------------
    |
    | What the package runs while it is enabled. `full` is the billing of a
    | SaaS application: the account hub, the scheduled runs and the effects
    | that send receipts, run dunning and issue credit notes. `payments` keeps
    | only what takes payments into payment accounts: the two tables of the
    | webhook deliveries and the runs of their effects, no account hub, no
    | admin console, no Cashier routes, no default effects, and of the
    | scheduled runs only `billing:prune`, which keeps the webhook records
    | within their retention. Any other value is refused at boot.
    |
    */

    'mode' => is_string($mode = env('BILLING_MODE')) && trim($mode) !== '' ? strtolower(trim($mode)) : 'full',

    /*
    |--------------------------------------------------------------------------
    | Default driver
    |--------------------------------------------------------------------------
    |
    | The payment driver used when none is named. Drivers register themselves
    | with the BillingManager (the Stripe, Mollie and Shopify drivers ship with
    | the package; other drivers register on the same contracts).
    |
    */

    'default' => env('BILLING_DRIVER', 'stripe'),

    /*
    |--------------------------------------------------------------------------
    | Stripe API version
    |--------------------------------------------------------------------------
    |
    | The dated Stripe API version every call and webhook runs against. The
    | package pins this itself and is tested against it — it is not inherited from
    | whatever version the installed SDK happens to ship, because Stripe versions
    | the shape of a webhook payload, and a routine `composer update` of the SDK
    | would otherwise move it silently under a mapper that reads raw fields.
    |
    | Leave it null to use the version the package was tested against. Override it
    | only deliberately, and re-run the live-Stripe suite against the new version
    | first — a mismatch is how a real billing event stops firing.
    |
    */

    'stripe' => [
        'api_version' => env('BILLING_STRIPE_API_VERSION'),
        // Where Stripe sends the customer after a payment step that leaves the page (3-D Secure outside
        // Stripe.js, PayPal, Klarna), for a charge confirmed on-session. Null rules such methods out, so
        // only a payment that stays on the page confirms there.
        'return_url' => env('BILLING_STRIPE_RETURN_URL'),

        // How the client of a Stripe payment account talks to Stripe: seconds until a request gives up and
        // seconds until a connection gives up (null keeps the SDK's 80 and 30), and how often a request that
        // failed on the network is sent again (null keeps the SDK's own setting, which ships at none). Inside a
        // web request the `request` set applies, so a caller waiting on Stripe hears at once that it cannot
        // answer; queue workers, the scheduler and Artisan take the `background` set. An application that gave
        // the Stripe SDK an HTTP client of another kind keeps it, with its own timeouts.
        'account_http' => [
            'request' => [
                'timeout' => is_numeric($stripeRequestTimeout = env('BILLING_STRIPE_ACCOUNT_REQUEST_TIMEOUT')) && (int) $stripeRequestTimeout >= 1 ? (int) $stripeRequestTimeout : 10,
                'connect_timeout' => is_numeric($stripeRequestConnectTimeout = env('BILLING_STRIPE_ACCOUNT_REQUEST_CONNECT_TIMEOUT')) && (int) $stripeRequestConnectTimeout >= 1 ? (int) $stripeRequestConnectTimeout : 3,
                'retries' => is_numeric($stripeRequestRetries = env('BILLING_STRIPE_ACCOUNT_REQUEST_RETRIES')) && (int) $stripeRequestRetries >= 0 ? (int) $stripeRequestRetries : 0,
            ],
            'background' => [
                'timeout' => is_numeric($stripeBackgroundTimeout = env('BILLING_STRIPE_ACCOUNT_BACKGROUND_TIMEOUT')) && (int) $stripeBackgroundTimeout >= 1 ? (int) $stripeBackgroundTimeout : null,
                'connect_timeout' => is_numeric($stripeBackgroundConnectTimeout = env('BILLING_STRIPE_ACCOUNT_BACKGROUND_CONNECT_TIMEOUT')) && (int) $stripeBackgroundConnectTimeout >= 1 ? (int) $stripeBackgroundConnectTimeout : null,
                'retries' => is_numeric($stripeBackgroundRetries = env('BILLING_STRIPE_ACCOUNT_BACKGROUND_RETRIES')) && (int) $stripeBackgroundRetries >= 0 ? (int) $stripeBackgroundRetries : null,
            ],
        ],
        // The customer-portal configuration every portal session opens with, a `bpc_...` id from the
        // Stripe dashboard. Null opens the account's default configuration, and what that allows,
        // canceling a subscription included, is decided in the dashboard alone.
        'portal_configuration' => env('BILLING_STRIPE_PORTAL_CONFIGURATION'),
        // The payment method types a customer can save, as Stripe's `payment_method_types`: `['card']` where the
        // application lists and charges cards alone. Read by `PaymentMethods::setupIntent()` and by the hosted page
        // of `addMethodUrl()`. Null offers every type enabled in the Stripe dashboard.
        'setup_payment_method_types' => null,
        // The country of the IBAN a bank transfer in euros on Stripe's checkout page goes to, where the billing address
        // names no country Stripe opens one in: `BE`, `DE`, `ES`, `FR`, `IE` or `NL`. Any SEPA bank can pay to each of
        // them. Null leaves such a transfer refused before Stripe hears of it.
        'bank_transfer_country' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Mollie
    |--------------------------------------------------------------------------
    |
    | Only read when `default` is `mollie`. The key is required there and the
    | driver refuses to build a client without one — an install that selects the
    | driver and forgets the key does not fail at boot, it fails at the first
    | charge, inside a scheduled run, against a real subscriber.
    |
    | A blank value counts as missing on purpose: a set-but-empty variable is
    | what a half-finished deployment leaves behind, and it reads as configured
    | to anybody looking at the file.
    |
    */

    'mollie' => [
        'api_key' => env('BILLING_MOLLIE_API_KEY'),

        // Where Mollie posts its status pings; customers return to the checkout URLs below. It must be
        // absolute and reachable from the internet, which is why it is configuration rather than a generated
        // route URL: a package cannot know the public host, and a URL generated from a CLI run — which is
        // exactly where the scheduled billing run creates payments — has no request to take the host from.
        //
        // Left null it falls back to the app URL joined with `billing.webhook_path`. That is right for a
        // single-host install and wrong for anything behind a tunnel in development, where the value has to
        // be the tunnel's, or the webhook is posted to a host Mollie cannot reach.
        'webhook_url' => env('BILLING_MOLLIE_WEBHOOK_URL'),

        // The payment methods this Mollie account offers at checkout. Configurable because Mollie enables
        // methods per account — a fixed list would be wrong for most installs in both directions at once,
        // offering something the account cannot take and hiding something it can.
        //
        // Left null, the driver falls back to the methods a mandate can exist for. Not an empty list:
        // empty reads as "this account can take no payments", and every screen that asks would render
        // nothing at all.
        'methods' => null,

        // The signing secret for Mollie's next-generation webhooks, which carry an HMAC-SHA256 in
        // `X-Mollie-Signature`. Accepts a list as well as a single string: rotation is a period where both
        // secrets are live, and without that an operator has to choose between rotating and losing
        // webhooks — which is not a choice, it is a reason not to rotate.
        //
        // Write the list comma-separated, which is what this line can carry and what Mollie's own package
        // documents: BILLING_MOLLIE_WEBHOOK_SECRET=old_secret,new_secret. Spacing and empty entries are
        // ignored, so a trailing comma costs nothing. Both are accepted for as long as both are set;
        // delete the old one when the dashboard no longer signs with it.
        //
        // Left null, nothing is checked: every ping is authenticated by the fetch the mapper does, since an
        // attacker cannot invent a status Mollie will confirm.
        //
        // Set it, and a request that carries a signature has to carry a valid one, and an unsigned request
        // shaped like a next-generation event (a `type` or an `entityId`) is refused, because that
        // generation signs every delivery. The classic ping Mollie sends for each payment names the
        // payment's id and nothing else and is never signed, whatever the dashboard says, so it is
        // accepted either way and authenticated by the fetch.
        'webhook_secret' => env('BILLING_MOLLIE_WEBHOOK_SECRET'),

        // Where each point-of-sale terminal stands, as an ISO 3166 country code. A sale at the counter is taxed
        // in the country it is made in, and Mollie reports no address for a terminal, so the country is yours to
        // state. Key an entry by a terminal's id ('term_…') or by a profile's id ('pfl_…') for every terminal of
        // that profile; a terminal's own entry wins. A terminal with no usable entry takes no sale.
        'terminal_countries' => [],

        // How the client of a payment account talks to Mollie: seconds until a request gives up, seconds until
        // a connection gives up (null keeps the application's own HTTP defaults), how often a request that
        // never reached Mollie is sent again, and the pause before the first retry, which grows by the same
        // step before each further one. Inside a web request the `request` set applies, so a caller waiting
        // on Mollie hears at once that it cannot answer; queue workers, the scheduler and Artisan take the
        // `background` set, which keeps the SDK's five retries.
        'account_http' => [
            'request' => [
                'timeout' => is_numeric($requestTimeout = env('BILLING_MOLLIE_ACCOUNT_REQUEST_TIMEOUT')) && (int) $requestTimeout >= 1 ? (int) $requestTimeout : 10,
                'connect_timeout' => is_numeric($requestConnectTimeout = env('BILLING_MOLLIE_ACCOUNT_REQUEST_CONNECT_TIMEOUT')) && (int) $requestConnectTimeout >= 1 ? (int) $requestConnectTimeout : 3,
                'retries' => is_numeric($requestRetries = env('BILLING_MOLLIE_ACCOUNT_REQUEST_RETRIES')) && (int) $requestRetries >= 0 ? (int) $requestRetries : 0,
                'retry_delay_ms' => 0,
            ],
            'background' => [
                'timeout' => is_numeric($backgroundTimeout = env('BILLING_MOLLIE_ACCOUNT_BACKGROUND_TIMEOUT')) && (int) $backgroundTimeout >= 1 ? (int) $backgroundTimeout : null,
                'connect_timeout' => is_numeric($backgroundConnectTimeout = env('BILLING_MOLLIE_ACCOUNT_BACKGROUND_CONNECT_TIMEOUT')) && (int) $backgroundConnectTimeout >= 1 ? (int) $backgroundConnectTimeout : null,
                'retries' => is_numeric($backgroundRetries = env('BILLING_MOLLIE_ACCOUNT_BACKGROUND_RETRIES')) && (int) $backgroundRetries >= 0 ? (int) $backgroundRetries : 5,
                'retry_delay_ms' => 1000,
            ],
        ],

        // The sandbox: Mollie without Mollie, for a local install, a staging system or a demo. On, the driver's client
        // answers every request from a store of its own instead of calling Mollie, in the shape Mollie answers in, so
        // the whole flow runs without an account or a key: a first payment and its mandate, a cycle, a failed payment
        // and its dunning, an add-on, a refund. A checkout is a page of this application that completes the payment at
        // once with `sandbox_outcome` (`paid`, `failed`, `canceled` or `expired`) and sends its ping to the webhook
        // route in the same request; a payment against a mandate gets the outcome as it is created. `sandbox_store`
        // names the cache store the sandbox keeps its objects in, null for the default store, and it keeps them
        // without expiry, because a mandate has to last until the cycle that charges it. Payment accounts keep
        // reaching Mollie. The driver refuses to boot with the sandbox on in production.
        'sandbox' => EnvSwitch::read(env('BILLING_MOLLIE_SANDBOX'), false, 'BILLING_MOLLIE_SANDBOX'),
        'sandbox_outcome' => env('BILLING_MOLLIE_SANDBOX_OUTCOME', 'paid'),
        'sandbox_store' => env('BILLING_MOLLIE_SANDBOX_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Shopify
    |--------------------------------------------------------------------------
    |
    | Only read when `default` is `shopify`, the driver for an app the Shopify
    | App Store sells: Shopify bills the merchants of such an app itself. The
    | shop of an owner is the permanent `*.myshopify.com` domain in the column
    | `customer.column` names, and the access token for it comes from your
    | binding of `ShopifyAccessTokens`.
    |
    */

    'shopify' => [
        // The client secret of your Shopify app. Shopify signs every webhook with it, and the driver refuses
        // to boot in production without it, because every subscription change would be refused. While a
        // secret is rotated, write both comma-separated: BILLING_SHOPIFY_CLIENT_SECRET=old_secret,new_secret.
        'client_secret' => env('BILLING_SHOPIFY_CLIENT_SECRET'),

        // The Admin API version every request names. Shopify supports a version for at least twelve months
        // after its release, so move it forward within that time.
        'api_version' => env('BILLING_SHOPIFY_API_VERSION', '2026-10'),

        // Whether subscriptions and purchases are opened as test charges, which a development store approves
        // without paying. Off unless set: a live store charged in test mode pays nothing.
        'test' => EnvSwitch::read(env('BILLING_SHOPIFY_TEST'), false, 'BILLING_SHOPIFY_TEST'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhook path and middleware
    |--------------------------------------------------------------------------
    |
    | The path the provider posts webhooks to, handled by the WebhookReceiver.
    | The route carries no middleware group (no CSRF) — the driver's verifier
    | authenticates the request by signature instead.
    |
    | webhook_middleware is added to both webhook routes, empty by default. The
    | package reads no network address anywhere, so it ships no throttle per
    | address: a host that wants one names it here, for instance
    | 'throttle:billing-webhooks' with a limiter of its own. Stripe and Mollie
    | answer a 429 by sending the delivery again later.
    |
    | webhook_domain is the host all three webhook routes answer on, for an
    | application whose machines call it on a host of its own, such as
    | 'api.example.test'. Left empty they answer on every host.
    |
    */

    'webhook_path' => env('BILLING_WEBHOOK_PATH', 'billing/webhook'),

    'webhook_middleware' => [],

    'webhook_domain' => env('BILLING_WEBHOOK_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Webhook effects
    |--------------------------------------------------------------------------
    |
    | Each effect a webhook triggers (sync the plan, credit an add-on, send the
    | dunning notice) runs in its own queued job, so a slow or failing effect can
    | neither hold the provider's request open nor take the other effects down
    | with it. Point them at a dedicated queue to keep billing work off the queue
    | your app's other jobs share; leave it null to use the default queue.
    |
    | That isolation needs an asynchronous connection. On a connection whose
    | driver is `sync` every effect runs inside the provider's request: one that
    | throws stops the effects after it and the provider reads a 500.
    | `billing:doctor` warns about such a connection.
    |
    | "tries" is how often a failing effect is retried before the job is marked
    | failed. It stays re-driveable after that: the delivery's raw payload is
    | stored, so `php artisan billing:webhooks:replay --failed` can run it again
    | long after the provider has stopped redelivering (Stripe gives up after
    | ~3 days).
    |
    */

    'webhooks' => [
        'connection' => env('BILLING_WEBHOOK_QUEUE_CONNECTION'),
        'queue' => env('BILLING_WEBHOOK_QUEUE'),
        'tries' => is_numeric($webhookTries = env('BILLING_WEBHOOK_TRIES')) && (int) $webhookTries >= 1 ? (int) $webhookTries : 5,
        // A window instead of a count of attempts, in minutes. Set it where a WebhookEffectMiddleware sends effects
        // back to the queue, as a RateLimited one does: a return then counts as no attempt, the queue hands the job
        // out until the window ends, and `tries` counts the exceptions the effect throws. Null keeps the count.
        'retry_until_minutes' => is_numeric($webhookWindow = env('BILLING_WEBHOOK_RETRY_UNTIL_MINUTES')) && (int) $webhookWindow >= 1 ? (int) $webhookWindow : null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Hosted-checkout return URLs
    |--------------------------------------------------------------------------
    |
    | Where a hosted checkout (a subscription, a one-time add-on, a hosted plan
    | change) sends the customer back to. Leave these unset and they default to the
    | account hub's own routes — success_url to the checkout-return route (which
    | reconciles the subscription onto the local row so a paying customer is never
    | shown "Free"), cancel_url to the plan screen. Set them only to override that.
    | The provider appends its own parameters.
    |
    | promotion_codes turns on Stripe's promotion-code field at checkout (on by
    | default). portal_return_url is where the hosted billing portal returns the
    | customer; it falls back to the subscription screen, never to success_url,
    | which expects a purchase that has just completed.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Starting a subscription with a local-engine driver
    |--------------------------------------------------------------------------
    |
    | A provider with no synchronous setup call establishes the mandate through a
    | first payment the customer completes on the provider's own page.
    |
    | subscribe_return_url is where they come back to. It falls back to
    | checkout.success_url, and an install that set neither is refused rather than
    | redirected to nowhere: the customer would complete a real payment and land on
    | an error page holding a mandate nothing told them about.
    |
    | mandate_verification_minor is what that first payment charges, in minor units
    | of the plan's currency. It appears on the customer's statement, which is why
    | it is configurable — and it is the smallest unit by default rather than the
    | plan price, because its purpose is to create a mandate. The first cycle is
    | billed by the engine on its own schedule, and collecting it here as well
    | would charge the customer twice for one period.
    |
    | collection_timing is when the engine collects each period: in_advance (the
    | default) charges a period when it begins, the first one right after the
    | mandate exists or when the trial ends, and settles a swap or a seat change
    | inside a paid period at once. in_arrears charges a period when it ends and
    | prices a swap or a seat change into that bill. Each subscription keeps the
    | timing it started with, so a change here reaches new subscriptions only.
    |
    */

    'subscribe_return_url' => env('BILLING_SUBSCRIBE_RETURN_URL'),

    'mandate_verification_minor' => is_numeric($mandateVerificationMinor = env('BILLING_MANDATE_VERIFICATION_MINOR')) && (int) $mandateVerificationMinor >= 1 ? (int) $mandateVerificationMinor : 1,

    'collection_timing' => env('BILLING_COLLECTION_TIMING', 'in_advance'),

    'checkout' => [
        'success_url' => env('BILLING_CHECKOUT_SUCCESS_URL'),
        'cancel_url' => env('BILLING_CHECKOUT_CANCEL_URL'),
        // Where an add-on purchase returns instead, finished or abandoned, for an application that sends a
        // subscription and a one-time purchase to different pages. Each falls back to the key above it.
        'purchase_success_url' => env('BILLING_CHECKOUT_PURCHASE_SUCCESS_URL'),
        'purchase_cancel_url' => env('BILLING_CHECKOUT_PURCHASE_CANCEL_URL'),
        'portal_return_url' => env('BILLING_PORTAL_RETURN_URL'),
        // Where a hosted "add a card" page returns the customer. `CheckoutUrls::paymentMethodsReturnUrl()`
        // has read this since it was written; it was never declared here, so the one key of the four
        // that an adopter could not discover by reading the published config was the one they were most
        // likely to need. Absent it still falls back to the payment-methods route, exactly as before.
        'payment_methods_return_url' => env('BILLING_PAYMENT_METHODS_RETURN_URL'),
        'promotion_codes' => EnvSwitch::read(env('BILLING_CHECKOUT_PROMOTION_CODES'), true, 'BILLING_CHECKOUT_PROMOTION_CODES'),
        // Whether a checkout asks the buyer for a tax ID. Unset, a checkout asks where the provider computes tax and
        // nowhere else. `true` asks on every checkout, with the provider computing tax or not, so a business gets its
        // ID onto the invoice either way. `false` never asks: Stripe reverse-charges on an ID's format before it
        // verifies the ID, so a platform that sells to consumers can leave the field out and charge every buyer the
        // tax of their country.
        // An empty line says nothing, as a missing one does.
        'tax_id_collection' => in_array($checkoutTaxIdCollection = is_string($rawTaxIdCollection = env('BILLING_CHECKOUT_TAX_ID_COLLECTION')) ? strtolower(trim($rawTaxIdCollection)) : $rawTaxIdCollection, [null, ''], true) ? null : ! in_array($checkoutTaxIdCollection, [false, '0', 'false', 'no', 'off'], true),
        // What the submit button of a hosted subscription checkout says, as Stripe's `submit_type`. `auto` leaves it
        // to Stripe, which writes "Subscribe" on a subscription; `pay` writes "Buy". A seller to consumers in Germany
        // sets `pay`, because the order button has to name the obligation to pay. An add-on purchase reads nothing
        // here: it is in payment mode, where Stripe's own choice is "Buy" already.
        'submit_type' => is_string($checkoutSubmitType = env('BILLING_CHECKOUT_SUBMIT_TYPE')) && trim($checkoutSubmitType) !== '' ? strtolower(trim($checkoutSubmitType)) : 'auto',
        // The text a hosted checkout shows beside its order button, per tier key and per add-on key: a translation key,
        // read in the locale of the request that opens the checkout, or the text itself. A seller to consumers in Germany
        // names the essential features, the price per billing period, the term and the cancellation conditions there
        // (§ 312j Abs. 2 BGB). Stripe shows up to 1200 characters. A tier or an add-on without an entry gets no text.
        'submit_message' => [
            'tiers' => [],
            'addons' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Owner model
    |--------------------------------------------------------------------------
    |
    | Who owns billing: "user" (each user is their own billing owner) or "team"
    | (the user's team owns billing and pays for seats). Resolved by the
    | BillingEntityResolver.
    |
    */

    'owner' => env('BILLING_OWNER', 'user'),

    /*
    | When owner is "team", the relation on the acting user that returns the team
    | which owns billing (resolved by the BillingEntityResolver). Ignored in
    | "user" mode.
    |
    | Point it at a relation that is the membership. A belongs-to or belongs-to-many
    | carries its own proof: the row exists because the user belongs to the team. A
    | pointer the user controls -- `current_team_id` and its kind -- does not: it keeps
    | answering after the user has been removed, and billing would follow it.
    |
    | If the relation here is such a pointer, implement
    | `Pushery\Billing\Contracts\VerifiesBillingMembership` on the team model. The
    | resolver asks any owner that can answer, and falls back to the acting user when the
    | answer is no -- the same direction it takes when team mode yields no team at all.
    */

    'team_relation' => 'team',

    /*
    |--------------------------------------------------------------------------
    | Seats
    |--------------------------------------------------------------------------
    |
    | When a team owner pays per seat, the billed quantity has to track the seats
    | it actually occupies. The package does not own the membership table (auth
    | domain), so it reads seats from a relation you name and re-syncs the provider
    | whenever your membership events fire. A user-owner app ignores all of this.
    |
    | - membership_relation: the relation on the team model that returns its members.
    |   HasSeats counts it for seatCount().
    | - active_status_column / active_status_value: filter the count to active members
    |   when the relation is not already scoped to them (a pending invite is not a paid
    |   seat). Leave the column null when the relation only ever returns active members.
    | - membership_events: your team join/leave/remove events. The queued
    |   SyncSeatsOnMembershipChange listener is registered on each, so a membership
    |   change re-syncs the seat count. Empty by default — nothing fires until you opt in.
    | - owner_properties: for an event that does not implement AffectsSeats, the
    |   listener reads the first of these properties that holds the team model.
    |
    */

    'seats' => [
        'membership_relation' => 'members',
        'active_status_column' => null,
        'active_status_value' => 'active',
        'membership_events' => [],
        'owner_properties' => ['team', 'owner'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Customer model
    |--------------------------------------------------------------------------
    |
    | The Eloquent model that owns a provider customer record, and the column it
    | stores the provider customer reference in (Cashier's default is stripe_id).
    | The driver's CustomerDirectory reads these to resolve a webhook's customer
    | reference back to the local owner. Leave the model null and a clone still
    | boots — but understand what stays off: with no model, no subscription webhook
    | can find its owner, so a paying customer's plan is never synced. Set this to
    | your billable model before you take a real payment.
    |
    | `models` names further models that own a provider customer on the same
    | column, such as an order that pays before the account it creates exists. A
    | webhook for one of their customers finds its owner there, after the
    | customer model, so a mandate the order gives by redirect is stored for it.
    |
    */

    'customer' => [
        'model' => env('BILLING_CUSTOMER_MODEL'),
        'column' => 'stripe_id',
        'models' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Host key type
    |--------------------------------------------------------------------------
    |
    | What your models are keyed by: "int", "uuid" or "ulid". Every column in this
    | package that references one of your models -- the billable on a subscription,
    | the merchant on a charge, the actor on an audit row -- is declared with this
    | type when its table is created.
    |
    | Get it wrong and the rows cannot be written at all. A UUID handed to a bigint
    | column is not slow, it is rejected by the database:
    |
    |     SQLSTATE[22P02]: invalid input syntax for type bigint: "01a0742a-..."
    |
    | One setting rather than one per table, because it is one answer: an application
    | keys its own models consistently, and a per-table choice would only produce
    | installations where half the schema cannot join to the other half. References
    | to this package's own models stay integers and are not affected.
    |
    | This is read when a table is created. Changing it afterwards does not alter
    | tables that already exist -- that is a data migration, and `billing:doctor`
    | reports the mismatch rather than leaving you to find it at the next insert.
    |
    | Not set, it follows the framework: `Schema::morphUsingUuids()` or
    | `Schema::morphUsingUlids()` in your application makes it `uuid` or `ulid`,
    | and without either it is `int`.
    |
    */

    'schema' => [
        'host_key_type' => env('BILLING_HOST_KEY_TYPE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Zero tier & tier column
    |--------------------------------------------------------------------------
    |
    | The fail-safe no-entitlement tier every resolver falls back to, and the
    | raw column the ColumnTierResolver reads (never the accessor).
    |
    */

    'zero_tier' => env('BILLING_ZERO_TIER', 'free'),

    'tier_column' => 'plan',

    /*
    |--------------------------------------------------------------------------
    | Subscription swap timing
    |--------------------------------------------------------------------------
    |
    | When a downgrade takes effect. An upgrade is always immediate (the customer
    | asked for more and pays the prorated difference). A downgrade defaults to
    | 'period_end' — the current cycle is already paid at the higher tier, so
    | moving down mid-cycle would owe a refund or take away paid-for access.
    | Set to 'immediate' to downgrade at once instead. Both the screen and the
    | swap read this one value, so they cannot disagree about when a change lands.
    |
    | warn_ending_within_days is how far ahead billing:subscriptions:warn
    | (scheduled daily) reminds an owner that a subscription they canceled ends,
    | while resuming still keeps the plan. Override per run with --days.
    |
    */

    'subscriptions' => [
        'downgrade_timing' => env('BILLING_DOWNGRADE_TIMING', 'period_end'),
        'warn_ending_within_days' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Store of the scheduled-change notes
    |--------------------------------------------------------------------------
    |
    | The cache store billing:run keeps two notes in. One holds back a scheduled
    | plan change the provider keeps until its charge is paid, so the hourly run
    | does not try it again, and raise another charge for it, before the hold
    | runs out. The other spaces the retries of a change that could not be
    | arranged at the provider ahead of time to one a day.
    |
    | Null keeps both on the default store, where a cache:clear or an
    | optimize:clear in a deploy empties them with everything else. To keep them
    | through that, name a store that shares no table, Redis database or
    | directory with the default store. PruneExpiredCacheKeys prunes it as well.
    |
    */

    'cache' => [
        'state_store' => env('BILLING_STATE_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Order-item preprocessors
    |--------------------------------------------------------------------------
    |
    | Steps that may reshape a billing cycle's lines before its order is written,
    | run in the order listed here. Each implements OrderItemPreprocessor and is
    | resolved through the container, so a step may declare its own dependencies.
    |
    | This is empty by default and that is the correct default: the local engine
    | bills the flat plan price, and what a cycle costs beyond that — metered
    | consumption, an application's own arithmetic — is a question only the
    | consuming application can answer. A driver that prices remotely (Stripe,
    | through meters) never reaches this at all.
    |
    | The order matters. A step that prices usage and a step that applies a
    | percentage discount give different answers depending on which runs first,
    | and this list is the only honest place for that decision.
    |
    | A step that throws aborts the cycle before it is claimed. That is
    | deliberate: a half-priced order would be charged against a total nothing
    | reproduces, and the claim would stop the next run from ever revisiting it.
    |
    */

    'order_item_preprocessors' => [],

    /*
    | Tiers the webhook never flips (admin-comped, e.g. an unlimited grant). The
    | plan-sync effect skips these in both directions.
    */

    'untouchable_tiers' => [],

    /*
    |--------------------------------------------------------------------------
    | Default currency
    |--------------------------------------------------------------------------
    |
    | Used where an amount has no explicit currency (e.g. a zero dunning fee).
    |
    */

    'currency' => env('BILLING_CURRENCY', 'EUR'),

    /*
    |--------------------------------------------------------------------------
    | Tiers
    |--------------------------------------------------------------------------
    |
    | The tier catalog, keyed by tier key. The ORDER is the upgrade ranking.
    | Each tier: label, optional byok/untouchable flags, an optional
    | provider_price (the remote price id, e.g. a Stripe price) and an optional
    | price_display ({amount in minor units, currency}) + interval. A tier with
    | no price_display is not purchasable (e.g. the free tier). The client only
    | ever submits a tier key — the price is resolved here (anti-price-injection).
    |
    | provider_price may be a single id (one provider) OR a per-provider map, so
    | one tier config carries the right id per driver:
    |     'provider_price' => ['stripe' => 'price_...'],
    |
    | Example:
    | 'pro' => [
    |     'label' => 'Pro',
    |     'provider_price' => env('BILLING_PRICE_PRO'),
    |     'price_display' => ['amount' => 1900, 'currency' => 'EUR'],
    |     'interval' => 'month',
    |     'dimensions' => ['requests'],
    | ],
    |
    | A tier may be sold at more than one interval under its one key. Each entry
    | under `intervals`, keyed by another interval, sells the same tier at that
    | one, with the same entitlements:
    |
    | 'pro' => [
    |     'provider_price' => env('BILLING_PRICE_PRO'),        // monthly
    |     'price_display' => ['amount' => 1900, 'currency' => 'EUR'],
    |     'intervals' => ['year' => [
    |         'provider_price' => env('BILLING_PRICE_PRO_YEARLY'),
    |         'price_display' => ['amount' => 19000, 'currency' => 'EUR'],
    |     ]],
    | ],
    |
    | Rotating a price in the provider does not strand your existing subscribers:
    | list the retired price ids under `legacy_prices` and a subscription still on
    | one resolves to this tier. A legacy price is read-only history — a new
    | subscription is always sold at `provider_price`.
    |
    | 'pro' => [
    |     'provider_price' => env('BILLING_PRICE_PRO'),  // what a new subscription is sold at
    |     'legacy_prices' => ['price_old_pro_2025'],     // still resolve to 'pro'
    | ],
    |
    | A tier may also bill for usage on top of its base fee — "19 EUR a month,
    | plus 0.50 EUR per 1 000 emails, first 10 000 included". Each entry under
    | `metered` is one such component, keyed by meter key:
    |
    | 'pro' => [
    |     'label' => 'Pro',
    |     'provider_price' => env('BILLING_PRICE_PRO'),   // the base fee item
    |     'price_display' => ['amount' => 1900, 'currency' => 'EUR'],
    |     'metered' => [
    |         'emails' => [
    |             'label' => 'Emails sent',
    |             'unit' => 'email',
    |             'provider_price' => env('BILLING_PRICE_EMAILS'), // a metered price
    |             'provider_meter' => 'emails_sent',               // the meter's event name
    |             'package_size' => 1000,                          // billed per 1 000
    |             'unit_price' => ['amount' => 50, 'currency' => 'EUR'],
    |             'included' => 10000,                             // free allowance
    |             'policy' => 'fair_use',                          // what happens past it
    |             'warn_threshold' => 0.8,                         // warn at 80% of the allowance (default)
    |             'grace' => 0,                                    // units a blocking meter may go past it (default 0)
    |         ],
    |     ],
    | ],
    |
    | Important — the allowance and the packaging must be configured on the
    | provider's price as well (a graduated tier priced at 0 up to `included`,
    | then a package of `package_size`), because the provider is what rates the
    | usage. The values here render the gauge and let a local engine rate the
    | same usage. Nothing cross-checks the two for you — if they drift, the gauge
    | and the invoice drift apart. Usage is reported raw: netting the allowance
    | locally as well would hand the customer twice the free units.
    |
    | For a pricing surface your application builds — a public /pricing page, or
    | an upgrade grid of its own — a tier may carry presentation-only metadata
    | that the shared PricingCatalog reads (never a view, so two surfaces cannot
    | drift). The account hub's plan list shows each plan's label and price only:
    |
    | 'pro' => [
    |     'label' => 'Pro',
    |     // ... price as above ...
    |     'features'  => ['pricing.pro.projects', 'pricing.pro.priority_support'], // ordered i18n KEYS, never raw text
    |     'highlight' => true,                    // render this card emphasized
    |     'badge'     => 'pricing.badge.popular', // an optional ribbon (also an i18n key)
    | ],
    |
    | `features` is a list of translation keys — your app owns the strings, in every
    | locale — which PricingCatalog::bulletsFor() resolves in order. `highlight` and
    | `badge` are optional; leaving them off renders a plain card.
    |
    | A tier may also say what kind of product it sells for the consumer-rights
    | profile, with the key an add-on carries: 'archetype' => 'download'. Unset, a
    | tier is a 'subscription', which is what it is. Set it only for a tier whose
    | right of withdrawal ends differently, and the subscription checkout then asks
    | for the buyer's declarations (PurchaseDeclarations::assertMaySubscribe()).
    |
    */

    'tiers' => [
        'free' => [
            'label' => 'Free',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Price changes
    |--------------------------------------------------------------------------
    |
    | A change of a tier's price, announced to every running subscription before
    | it applies. Each change names its kind ('plan' for the base price of a
    | tier, 'metered' for the price per package of its meters), the day it is
    | announced on, the day it takes effect, the new prices in minor units of
    | the currency they are priced in, and what changes in the words of the
    | announcement, English required. A change of kind 'metered' names its
    | prices by tier and meter: 'prices' => ['pro' => ['emails' => 80]]. A
    | change that breaks a rule is announced to nobody, and billing:doctor names
    | every rule it breaks.
    |
    | notice_months is the notice each kind needs, in full calendar months: the
    | month an announcement falls into never counts. A subscription told late
    | gets the full notice from the day it was told, and one billed yearly keeps
    | its price to its next renewal. The package bills the new price itself
    | where Mollie is the driver.
    |
    | A price the application puts on lines it prices itself changes under a
    | kind of the application's own, whose notice notice_months sets under the
    | kind's name. Such a change names the tiers it reaches instead of prices:
    | 'kind' => 'storefront', 'tiers' => ['pro']. The package announces it and
    | records the day it holds from for each subscription, and bills no price
    | for it: the application reads that day with PriceChanges::holdsFrom().
    |
    |   'changes' => [
    |       'pro-2027' => [
    |           'kind' => 'plan',
    |           'announce_on' => '2026-12-01',
    |           'effective_on' => '2027-02-01',
    |           'prices' => ['pro' => 2400],
    |           'text' => ['en' => 'Pro costs 24.00 a month.'],
    |       ],
    |   ],
    |
    */

    'price_changes' => [
        'changes' => [],
        'notice_months' => [
            'plan' => 1,
            // The price per package of a meter, apart from the base price.
            'metered' => 1,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Metered dimensions
    |--------------------------------------------------------------------------
    |
    | Extra dimensions a custom UsageProvider reports, keyed by dimension key:
    | {label, unit, period, warn_threshold}. The default CounterUsageProvider
    | does not read this — it derives its dimensions from each tier's `metered`
    | components above, so what an owner sees on the usage screen is exactly
    | what they are billed for.
    |
    */

    'dimensions' => [],

    /*
    |--------------------------------------------------------------------------
    | Metering
    |--------------------------------------------------------------------------
    |
    | How recorded usage is handed to the provider that bills it. The flush runs
    | every minute (billing:usage:flush) and retries with exponential backoff, so
    | a provider outage delays billing rather than losing it.
    |
    | max_attempts is a deadline, not a limit: past it the usage is marked failed
    | and logged as an error, because it is revenue that will not be collected
    | unless someone acts. Do not raise it to hide a persistent failure. It reads
    | BILLING_METERING_MAX_ATTEMPTS, tested before it is trusted: a value that is
    | not a number lands on 8, never on zero.
    |
    | stall_hours is the other deadline: how long usage may sit unreported in the
    | outbox before billing:usage:reconcile calls it a stall (a UsageBacklogStalled
    | event) rather than a passing outage. Set it under your provider's back-dated
    | acceptance window — past that window the usage cannot be billed at all.
    |
    | closed_period_grace_minutes is how long after a billing period ends its
    | usage can still reach that period's invoice. Stripe keeps a cycle invoice
    | as a draft for an hour by default, and an account can set up to 72 hours.
    | Usage of an ended period that reaches the flush later than that would be
    | counted in the provider's meter and billed on no invoice, so it is marked
    | failed and logged as an error instead. Set it to your account's grace.
    |
    | The three read BILLING_METERING_BACKOFF_SECONDS, BILLING_METERING_STALL_HOURS
    | and BILLING_METERING_CLOSED_PERIOD_GRACE_MINUTES, tested like max_attempts: a
    | value that is not a number keeps the shipped one. The grace may be 0; the
    | backoff and the stall need at least 1.
    |
    */

    'metering' => [
        'max_attempts' => is_numeric($maxAttempts = env('BILLING_METERING_MAX_ATTEMPTS')) && (int) $maxAttempts >= 1 ? (int) $maxAttempts : 8,
        'backoff_seconds' => is_numeric($backoffSeconds = env('BILLING_METERING_BACKOFF_SECONDS')) && (int) $backoffSeconds >= 1 ? (int) $backoffSeconds : 60,
        'stall_hours' => is_numeric($stallHours = env('BILLING_METERING_STALL_HOURS')) && (int) $stallHours >= 1 ? (int) $stallHours : 6,
        'closed_period_grace_minutes' => is_numeric($closedPeriodGrace = env('BILLING_METERING_CLOSED_PERIOD_GRACE_MINUTES')) && (int) $closedPeriodGrace >= 0 ? (int) $closedPeriodGrace : 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Usage reservations
    |--------------------------------------------------------------------------
    |
    | How long a hold on a metered allowance stands before it is handed back.
    | UsageRecorder::meter() claims the allowance before the work runs, so a
    | hard limit cannot be oversold by requests firing in parallel — but a worker
    | killed between claiming and recording would hold that allowance forever, and
    | the owner would be refused requests they never spent. Every hold therefore
    | expires, and `billing:usage:flush` (scheduled every minute) reclaims it.
    |
    | Set it comfortably longer than your slowest metered request, and shorter
    | than you would tolerate an owner being short of allowance they did not use.
    |
    | `spend_cap` limits what usage past the included allowance may cost an owner
    | per billing period. Off by default. Once on, an owner who never set a cap of
    | their own (SpendCaps::set()) gets `default`, in minor units of
    | `billing.currency`, so 0 allows no usage past the allowance at all.
    |
    */

    'usage' => [
        'hold_seconds' => is_numeric($usageHoldSeconds = env('BILLING_USAGE_HOLD_SECONDS')) && (int) $usageHoldSeconds >= 1 ? (int) $usageHoldSeconds : 900,
        'spend_cap' => [
            'enabled' => EnvSwitch::read(env('BILLING_USAGE_SPEND_CAP'), false, 'BILLING_USAGE_SPEND_CAP'),
            'default' => is_numeric($usageSpendCapDefault = env('BILLING_USAGE_SPEND_CAP_DEFAULT')) && (int) $usageSpendCapDefault >= 0 ? (int) $usageSpendCapDefault : 0,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit ledger
    |--------------------------------------------------------------------------
    |
    | What the billing audit ledger records. 'money' (the default) writes every
    | money movement and entitlement/state change — comps, refunds, credits,
    | dunning, plan grants and revokes, in-app cancels and swaps, erasure — the
    | events an auditor, or a "why is this customer on free?" question, needs. It
    | is always on and never noisy.
    |
    | 'all' additionally records the high-volume, navigational and read-side
    | events (a customer opening checkout or adding a card). Turn it on when you
    | want a complete trail and can carry the volume.
    |
    */

    'audit' => [
        'level' => env('BILLING_AUDIT_LEVEL', 'money'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Erasure & retention (personal data)
    |--------------------------------------------------------------------------
    |
    | `billing:erase {owner}` answers a right-to-erasure request. It purges the
    | owner's operational rows, as a buyer and as a merchant, and scrubs the
    | personal data out of the webhook payloads the package kept. The package
    | stores no provider API keys; if your app does, erasing them is yours.
    |
    | It deliberately does not delete their invoices. A valid invoice has to carry
    | the buyer's name and address (§14 UStG) and has to be kept for years (§147 AO,
    | §14b UStG) — the right to erasure yields to a legal retention obligation
    | (GDPR Art. 17(3)(b)). Those rows are unlinked from the owner and kept, and
    | `billing:prune` removes them once the retention window closes. Check the
    | window against your own jurisdiction: the default is the German one.
    |
    | forget_customer additionally deletes the customer at the provider. That is
    | irreversible and it cancels their live subscriptions there, so it is off by
    | default — turn it on deliberately. The provider keeps its own invoice and
    | charge records regardless.
    |
    | merchant_subscriptions decides what happens to the subscriptions fans hold
    | with a merchant whose account is deleted. `now` ends them immediately;
    | `period_end` lets each run to the end of the period the fan paid for and
    | renew no more. Any other value reads as `now`. Either way their rows go
    | with the merchant, so the package no longer sees a subscription that runs
    | on to the end of its period.
    |
    */

    'erasure' => [
        'forget_customer' => EnvSwitch::read(env('BILLING_ERASURE_FORGET_CUSTOMER'), false, 'BILLING_ERASURE_FORGET_CUSTOMER'),
        'merchant_subscriptions' => env('BILLING_ERASURE_MERCHANT_SUBSCRIPTIONS', 'now'),
    ],

    'retention' => [
        // Long past the provider's own redelivery window (Stripe gives up after ~3 days), which is the
        // only reason the payload is kept at all.
        'webhook_payload_days' => is_numeric($webhookPayloadDays = env('BILLING_RETENTION_WEBHOOK_PAYLOAD_DAYS')) && (int) $webhookPayloadDays >= 1 ? (int) $webhookPayloadDays : 90,

        // How long a delivery row is kept, and the handled effect runs that go after it. The row is the dedup that
        // keeps an event a provider sends again from being processed twice, and Stripe's CLI resends an event for up
        // to 30 days after it was created, so a value under 31 counts as 31. A row never goes before its payload, so
        // the later of the two windows decides.
        'webhook_event_days' => is_numeric($webhookEventDays = env('BILLING_RETENTION_WEBHOOK_EVENT_DAYS')) && (int) $webhookEventDays >= 1 ? (int) $webhookEventDays : 90,

        // The invoice window: an erased owner's retained invoices are kept eight years (2920 days) — §14b
        // Abs. 1 UStG n. F. The clock is counted from the END of the year the invoice was issued (§147 Abs. 4
        // AO), which billing:prune anchors to; a shorter window refuses to boot. This is a floor and a
        // default: set your own for another jurisdiction. Deliberately not the same as audit_days below —
        // over-retaining an invoice to the ten-year book window keeps personal data two years past its
        // obligation, in breach of storage limitation (Art. 5(1)(e)).
        'erased_financial_days' => is_numeric($erasedFinancialDays = env('BILLING_RETENTION_ERASED_FINANCIAL_DAYS')) && (int) $erasedFinancialDays >= 1 ? (int) $erasedFinancialDays : 2920,

        // The book/batch window for the audit ledger: ten years (§257 HGB / §147 AO) — longer than the
        // invoice window above on purpose. The two numbers (3650 vs 2920) are different windows for different
        // record classes, not a value that got out of sync; do not "unify" them. The produced tax returns
        // and seller-reporting records keep this window too, counted from the END of the year a record was
        // produced in, and so do the filings of a reporting period, which go together once the youngest of
        // them has had it.
        'audit_days' => is_numeric($auditDays = env('BILLING_RETENTION_AUDIT_DAYS')) && (int) $auditDays >= 1 ? (int) $auditDays : 3650,

        // How long the evidence for a sale's country is kept. Deliberately longer than the document window
        // and deliberately its own key: the two come from different obligations, and merging them would
        // prune the evidence years before the return it justifies stops being examinable — leaving a filed
        // figure with nothing behind it.
        'place_evidence_days' => is_numeric($placeEvidenceDays = env('BILLING_RETENTION_PLACE_EVIDENCE_DAYS')) && (int) $placeEvidenceDays >= 1 ? (int) $placeEvidenceDays : 3650,

        // The escape hatch for a jurisdiction whose invoice minimum genuinely is shorter than the German
        // floor above. Left false, a shorter erased_financial_days refuses to boot rather than prune tax
        // records early. It is declared here rather than left as an undocumented read, because a fail-closed
        // guard whose opt-out appears in no published file is one a consumer can only discover by hitting it.
        'allow_below_statutory_minimum' => EnvSwitch::read(env('BILLING_RETENTION_ALLOW_BELOW_STATUTORY_MINIMUM'), false, 'BILLING_RETENTION_ALLOW_BELOW_STATUTORY_MINIMUM'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Quota
    |--------------------------------------------------------------------------
    |
    | The metered-quota gate. Apply it per route with the `billing.quota:<meter>`
    | middleware (optionally `billing.quota:<meter>,<units>`) to refuse a request
    | that would take the owner past a blocking allowance (a hard_stop / refuse
    | meter). A degrade or fair-use meter is never blocked by the gate. `status` is
    | the HTTP code a blocked request aborts with.
    |
    */

    'quota' => [
        'status' => 429,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cards
    |--------------------------------------------------------------------------
    |
    | The proactive card-expiry warner (billing:cards:warn, scheduled daily) nudges
    | an owner whose default card expires within this many days — the biggest
    | preventable cause of involuntary churn. Override per run with --days.
    |
    */

    'cards' => [
        'warn_within_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Add-ons
    |--------------------------------------------------------------------------
    |
    | One-time purchasable add-ons, keyed by add-on key: {label, provider_price,
    | price_display}. Like tiers, the client submits the add-on key, never a price.
    |
    | An add-on grants either money credit (the default for an add-on with no
    | `grants` and no `archetype`, or with the `voucher` archetype — it lands on the
    | owner's balance and reduces their next invoice) OR usage units of a meter.
    | An add-on with any other archetype is a product and credits nothing, and so
    | is a work the register of works maps it to:
    |
    |   'extra_emails' => [
    |       'label' => 'Extra emails',
    |       'provider_price' => 'price_...',
    |       'price_display' => ['amount' => 3000, 'currency' => 'EUR'],
    |       'grants' => ['meter' => 'emails', 'units' => 1000],
    |   ],
    |
    | Granted units are prepaid: they never expire (the tier's per-cycle `included`
    | allowance does), and usage spends the free allowance first and only then the
    | units the owner paid for. Prepaid-covered usage is netted out before the
    | provider is told about it, so the customer is never billed for units they
    | already bought. A refund claws back the units they have not used yet.
    |
    | An optional `archetype` says what kind of thing the add-on is, using one of
    | the nine product archetypes. It is what lets the package answer the questions
    | that depend on the kind rather than the price -- and the one it answers today
    | is the consumer-withdrawal right, which decides whether provision may begin
    | before the buyer has confirmed anything:
    |
    |   'novel' => [
    |       'label' => 'A novel',
    |       'provider_price' => 'price_...',
    |       'archetype' => 'download',
    |   ],
    |
    | Optional, and absent means unclassified rather than a default -- a guessed
    | archetype is a guessed tax treatment and a guessed withdrawal right, and both
    | raise no error when wrong. With no consumer-rights profile set, nothing reads it. A
    | value that is not one of the archetypes is refused rather than resolved to
    | null, because a typo is not the same thing as "nobody classified this".
    |
    | An add-on that is goods sold for a merchant can say how it ships, with the
    | facts that decide whether the platform is treated as supplying it itself:
    |
    |   'mug' => [
    |       'label' => 'A mug',
    |       'provider_price' => 'price_...',
    |       'archetype' => 'consumer_goods',
    |       'consignment' => ['imported' => false, 'goods_located_in' => 'DE', 'description' => 'A mug'],
    |   ],
    |
    | `imported` with `intrinsic_value_minor` in euro cents for a consignment that
    | enters the Union with the sale, `goods_located_in` for goods already in it,
    | and `new_means_of_transport`, `installed_or_assembled`, `subject_to_excise`
    | and `basis` where they apply. `description` and `quantity` name the goods,
    | which a sale the platform makes itself needs. Absent, the hosted purchase
    | classifies as it does without a consignment; a value that is not one is
    | refused.
    |
    */

    'addons' => [],

    /*
    |--------------------------------------------------------------------------
    | Dunning ladder
    |--------------------------------------------------------------------------
    |
    | The multi-level dunning ladder, in order. Each rung: {after_days, optional
    | fee {amount, currency}, optional label}. The delinquency clock is a
    | timestamp, never a gateway status.
    |
    | `billing:dunning:advance` (scheduled daily) walks this ladder: each run sends
    | the next rung's suspension warning once its after_days is reached, and charges
    | its `fee` if one is set (added to the owner's next invoice). Add a fee to a
    | rung to charge it:
    |
    |     ['after_days' => 14, 'label' => 'Final notice',
    |      'fee' => ['amount' => 500, 'currency' => 'EUR']],
    |
    */

    'dunning' => [
        ['after_days' => 3, 'label' => 'First reminder'],
        ['after_days' => 7, 'label' => 'Second reminder'],
        ['after_days' => 14, 'label' => 'Final notice'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Default interest
    |--------------------------------------------------------------------------
    |
    | Interest on a cycle paid late, opened as an order of its own once the
    | cycle is paid and collected right after it. Off while `after_days` is
    | null. Once set, a cycle earns interest from the day after that many days
    | have passed since it fell due, which is when it was first charged, until
    | the day its payment is recorded, both counted. Each day earns at the base
    | rate that held on it plus the surcharge for the owner's kind, a business
    | or a consumer, in percentage points, and is a 365th of its year, or a
    | 366th in a leap year. Like a late fee, the interest is compensation and
    | its document is outside the scope of VAT.
    |
    | German law as the example: § 288 BGB adds 9 points between businesses and
    | 5 points for a consumer, from the 31st day after the payment fell due
    | (`after_days` 30). The base rate of § 247 BGB moves on 1 January and
    | 1 July, and the application keeps `base_rates` current: `Y-m-d` mapped to
    | the rate in percent, each holding from its date until the next one, and
    | at most to the end of its half-year, 30 June or 31 December. A day before
    | the first date earns nothing, and so does a day past the half-year of the
    | newest date before it. An application that takes the rate from elsewhere
    | binds Pushery\Billing\Contracts\BaseInterestRates.
    |
    | A business that pays a cycle late also owes the lump sum `lump_sum`
    | names, in minor units with its currency, opened once for the cycle as an
    | order of its own beside the interest: § 288 (5) BGB gives a creditor 40
    | euros, `['amount' => 4000, 'currency' => 'EUR']`. Null opens none, and an
    | owner who is no business never owes one.
    |
    */

    'dunning_interest' => [
        'after_days' => null,
        'surcharge' => ['business' => 9, 'consumer' => 5],
        'base_rates' => [],
        'lump_sum' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cure window
    |--------------------------------------------------------------------------
    |
    | How many days a subscription in arrears may still be rescued before it
    | expires for good. A daily reminder goes out on each day of this window.
    |
    | This is a sibling of the ladder above, not a rung of it, because the two
    | answer different questions. The ladder decides which surfaces a delinquent
    | customer loses as time passes; this decides how long the relationship
    | itself survives.
    |
    | It applies to marketplace subscriptions only. The window exists because a
    | customer holds several subscriptions to several merchants and loses only
    | the ones in arrears; a single-seller install keeps the ladder, where
    | nothing is ever canceled. The sweeps therefore select rows that came
    | through the marketplace rather than installs that have the flag on — a
    | single-seller install has no such row, so it stays byte-identical whatever
    | the flag does, and switching the flag on never pulls the platform's own
    | subscriptions into a rule they were not sold under.
    |
    | Floors at one day: a window of zero would put the reminder and the expiry
    | on the same day, which tells the customer nothing they can act on.
    |
    */

    'dunning_cure_window_days' => is_numeric($dunningCureWindowDays = env('BILLING_DUNNING_CURE_WINDOW_DAYS')) && (int) $dunningCureWindowDays >= 1 ? (int) $dunningCureWindowDays : 7,

    /*
    |--------------------------------------------------------------------------
    | Dunning block status
    |--------------------------------------------------------------------------
    |
    | The HTTP status the `billing.dunning` middleware returns to a non-browser
    | request (API / JSON) from an owner whose payment has failed. A browser
    | request is redirected to the payment-recovery screen instead; this status
    | is what an API client sees. 402 Payment Required is the natural default.
    |
    */

    'dunning_status' => 402,

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | Where a billing notice goes. Mail by default. An app that keeps an in-app
    | feed adds 'database' — every billing notification already carries a
    | toArray() payload, so the database channel works the moment you switch it
    | on (run Laravel's own notifications migration first).
    |
    | This chooses the transport only, never whether the customer is told. Billing
    | notices are transactional and non-suppressible: a preference screen must not
    | offer to switch off "your payment failed". An empty/unusable value here falls
    | back to mail rather than sending nothing.
    |
    | A notice the queue fails to send is tried again: `tries` times in all, with
    | `backoff` seconds before each retry, the last wait for every retry after it.
    | A mail server that turns a message away for a passing reason has not taken
    | it, so another try does not deliver it twice, and each channel is a job of
    | its own, so a retry repeats only the channel that failed. A value that is
    | not a positive whole number, or a list of them, reads as the shipped one.
    |
    */

    'notifications' => [
        'channels' => ['mail'],
        'tries' => 3,
        'backoff' => [60, 300],
    ],

    /*
    |--------------------------------------------------------------------------
    | Realtime
    |--------------------------------------------------------------------------
    |
    | Opt-in live refresh for the account-hub screens. Off by default: the billing
    | events only broadcast when this is on and a broadcaster (e.g. Reverb) is
    | configured, so a plain install (or a native app) has nothing on the wire and
    | falls back to a bounded poll. Switch it on once your Echo/Reverb is wired.
    |
    */

    'realtime' => [
        'enabled' => EnvSwitch::read(env('BILLING_REALTIME'), false, 'BILLING_REALTIME'),

        /*
         * Whether this package renders somewhere for those toasts to land.
         *
         * Off by default, and that default is the whole decision. The bridge dispatches a `wirekit-toast`
         * browser event; the consumer for whom that already works is a WireKit host, whose own toast region
         * reads exactly this event. Shipping a second region on by default would show that consumer every
         * toast twice — a regression visible only in a browser.
         *
         * Turn it on if your application has no toast region of its own. You then get a minimal one: two
         * `aria-live` containers (polite for info and success, assertive for warning and danger) and a small
         * inline listener that appends the message and dismisses it after a few seconds. It brings no UI kit
         * and no build step.
         *
         * The third option is neither: leave this off and write your own one-line listener on
         * `wirekit-toast`, reading `detail.message` and `detail.variant`.
         */
        'render_toast_region' => EnvSwitch::read(env('BILLING_REALTIME_TOAST_REGION'), false, 'BILLING_REALTIME_TOAST_REGION'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Coupons
    |--------------------------------------------------------------------------
    |
    | Package-owned discount codes, keyed by the exact code the customer enters.
    | Each is either a percentage off (`percent`, 1..100) OR a fixed amount off
    | (`amount` in minor units + `currency`), with an optional `expires_at`: a
    | date the code still resolves on, through the end of that day, or a moment
    | with a time of day at which it stops. The package resolves a code to a
    | Discount (DiscountResolver) — the neutral model the local engine's invoice
    | math will apply.
    |
    | For the Stripe driver, add `stripe_coupon` (a Stripe coupon or promotion-code
    | id): when a visitor enters the code at checkout it is passed through as a
    | Checkout Session discount, and Stripe owns the money math plus its native
    | max_redemptions / redeem_by. A code without `stripe_coupon` still resolves
    | (and validates in the UI) but applies no discount at Stripe.
    |
    | This map carries no issuer: a code declared here is the platform's and
    | resolves on every sale, a merchant's included. A code only one seller
    | should honor is a `billing_coupons` row issued by that seller; a live row
    | answers ahead of this map for that seller's sales.
    |
    | Example:
    | 'coupons' => [
    |     'WELCOME10' => ['percent' => 10, 'stripe_coupon' => 'coupon_welcome10'],
    |     'LAUNCH5'   => ['amount' => 500, 'currency' => 'EUR', 'expires_at' => '2026-12-31'],
    | ],
    |
    */

    'coupons' => [],

    /*
    |--------------------------------------------------------------------------
    | Runtime
    |--------------------------------------------------------------------------
    |
    | Where the account hub renders: "web" (a browser) or "native" (a mobile app
    | webview). Navigation items flagged web_only are hidden on a native runtime —
    | for flows an app store forbids from being completed in-app (e.g. account
    | deletion or a link out to an external billing portal).
    |
    */

    'runtime' => env('BILLING_RUNTIME', 'web'),

    /*
    |--------------------------------------------------------------------------
    | External billing link-out (No-/external-Merchant-of-Record)
    |--------------------------------------------------------------------------
    |
    | For a mode where an external merchant of record owns billing (an app store's
    | subscription management, a portal of the platform's own), set this to that
    | portal's URL. The account hub then links out to it for billing management
    | instead of offering in-app checkout it is not the merchant of record for.
    | The value is scheme-restricted (only absolute http/https with a host passes,
    | via SafeExternalUrl); anything else is ignored and link-out stays off.
    |
    */

    'link_out' => env('BILLING_LINK_OUT'),

    /*
    |--------------------------------------------------------------------------
    | Hosts of the provider's pages
    |--------------------------------------------------------------------------
    |
    | A page of the payment provider (the checkout, the page that adds a card,
    | the customer portal, a merchant's onboarding) is handed out only when
    | its address is https and on a host the driver names:
    | `checkout.stripe.com`, `billing.stripe.com` and `connect.stripe.com` for
    | Stripe, `www.mollie.com` for Mollie. Any other host in the provider's
    | answer is refused and logged. List further hosts here, such as the
    | custom domain your Stripe account serves Checkout and the portal from.
    |
    */

    'redirect_hosts' => [],

    /*
    |--------------------------------------------------------------------------
    | Provider budget
    |--------------------------------------------------------------------------
    |
    | How many calls to the payment provider one payer may make: `calls` in every
    | `seconds`. Each render or action of an account screen that asks the provider
    | takes one, a screen of the application's own takes one through
    | ProviderCallBudget::spend(), and both count against the same budget. A
    | request past it is answered 429 before the provider is asked. A `calls` of
    | null switches the budget off for an application that limits these requests
    | itself; any other value that is not a positive whole number reads as the
    | shipped one. BILLING_PROVIDER_BUDGET_CALLS and BILLING_PROVIDER_BUDGET_SECONDS
    | set both from the environment.
    |
    */

    'provider_budget' => [
        'calls' => is_numeric($providerBudgetCalls = env('BILLING_PROVIDER_BUDGET_CALLS')) && (int) $providerBudgetCalls >= 1 ? (int) $providerBudgetCalls : 30,
        'seconds' => is_numeric($providerBudgetSeconds = env('BILLING_PROVIDER_BUDGET_SECONDS')) && (int) $providerBudgetSeconds >= 1 ? (int) $providerBudgetSeconds : 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Admin console
    |--------------------------------------------------------------------------
    |
    | The optional publishable admin console (billing metrics, the audit log, and a
    | comp-a-tier action) mounts under `prefix` behind `middleware`, and every access
    | is authorized against the `ability` Gate — which your app defines. Until you
    | define it, the Gate denies everyone (fail-closed), so the console is never open
    | by accident. It renders only when Livewire is installed.
    |
    */

    'admin' => [
        // Whether the console is mounted at all. An application with a back office of its own turns it off, and the
        // console's route and Livewire component are then not registered.
        'enabled' => EnvSwitch::read(env('BILLING_ADMIN_ENABLED'), true, 'BILLING_ADMIN_ENABLED'),
        'ability' => env('BILLING_ADMIN_ABILITY', 'billing-admin'),
        'prefix' => env('BILLING_ADMIN_PREFIX', 'admin/billing'),
        'middleware' => ['web', 'auth'],

        // The Blade layout the console renders in. The default is a page of its own, which is right for
        // an application without a back office; one with a back office names its own layout here and the
        // console takes its place in that shell, beside the rest of the admin navigation, instead of a
        // published copy of the package's layout. The account hub has the same lever in `account.layout`.
        'layout' => env('BILLING_ADMIN_LAYOUT', 'billing::layouts.admin'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Account-hub navigation
    |--------------------------------------------------------------------------
    |
    | The account-hub nav items, keyed by item key. Each needs a label (an i18n
    | key or literal) and a route; icon and order are optional (items sort by
    | order, ties keeping config order). Malformed items are dropped. The screens
    | render whatever is listed here, so a consumer can add, reorder or remove
    | sections without touching the package.
    |
    | The default below is the full hub. Reorder, relabel or remove any of it — the
    | route names are the ones the package registers (billing.account.{overview,
    | subscription,plan,invoices,payment-methods,usage,recovery,danger,portal}).
    |
    */

    'navigation' => [
        'subscription' => ['label' => 'billing::account.nav.subscription', 'route' => 'billing.account.subscription', 'group' => 'subscription', 'order' => 10],
        'plan' => ['label' => 'billing::account.nav.plan', 'route' => 'billing.account.plan', 'group' => 'subscription', 'order' => 20],
        'payment-methods' => ['label' => 'billing::account.nav.payment_methods', 'route' => 'billing.account.payment-methods', 'group' => 'billing', 'order' => 30],
        'invoices' => ['label' => 'billing::account.nav.invoices', 'route' => 'billing.account.invoices', 'group' => 'billing', 'order' => 40],
        'usage' => ['label' => 'billing::account.nav.usage', 'route' => 'billing.account.usage', 'group' => 'usage', 'order' => 50],
        'usage-history' => ['label' => 'billing::account.nav.usage_history', 'route' => 'billing.account.usage-history', 'group' => 'usage', 'order' => 55],
        'recovery' => ['label' => 'billing::account.nav.recovery', 'route' => 'billing.account.recovery', 'group' => 'billing', 'order' => 60],
        'danger' => ['label' => 'billing::account.nav.danger', 'route' => 'billing.account.danger', 'group' => 'account', 'web_only' => true, 'order' => 70],
    ],

    /*
    |--------------------------------------------------------------------------
    | Suspension ladder
    |--------------------------------------------------------------------------
    |
    | Per-surface lockout thresholds, keyed by surface name. The value is the
    | dunning-level position at which that surface locks — the surface is locked
    | once the owner reaches that level or higher, so different surfaces can be
    | withdrawn at different stages of delinquency (e.g. lock the API early, the
    | dashboard last). A surface with no threshold never locks.
    |
    | Example:
    | 'suspension' => [
    |     'api'       => 2,
    |     'dashboard' => 3,
    | ],
    |
    */

    'suspension' => [],

    /*
    |--------------------------------------------------------------------------
    | Tax
    |--------------------------------------------------------------------------
    |
    | How tax is computed: "provider" (defer to a provider that supports it),
    | "eu_oss" (the static EU-OSS VAT table) or "none" (never add tax). Tax is a
    | driver-capability decision, not a checkout option the neutral layer sets.
    |
    */

    'tax' => env('BILLING_TAX', 'none'),

    /*
    |--------------------------------------------------------------------------
    | Tax rate matrix
    |--------------------------------------------------------------------------
    |
    | Rates keyed by destination country and supply category, for jurisdictions
    | that tax some supplies at a reduced rate. Null (the default) means the
    | built-in standard-rate table answers on its own, exactly as before.
    |
    | This is a sibling key, deliberately. "tax" above is a scalar that selects
    | the calculator; turning it into an array to hold sub-keys would make it
    | match no mode, and an unresolvable mode is refused at boot — so the whole
    | application would stop rather than charge nothing. Keeping the new
    | shape next to it leaves the old key's type and value range untouched.
    |
    | Rates are basis points (1900 = 19%), like every other rate in this package.
    | "valid_from" is the day the table was known to be correct; the doctor
    | command reports how old it is, because a rate table with no date goes on
    | answering with the confidence of the day it was written.
    |
    | Example:
    | 'tax_matrix' => [
    |     'valid_from' => '2026-01-01',
    |     'max_age_days' => 180,
    |     'rates' => [
    |         'DE' => ['standard' => 1900, 'reduced' => 700],
    |         'AT' => ['standard' => 2000, 'reduced' => 1000],
    |     ],
    | ],
    |
    | 'max_age_days' is how old this table may get before `billing:doctor` calls it
    | out, and it defaults to 180. It lives inside the matrix rather than beside it
    | because the answer depends on the table: a hand-maintained one for two
    | countries can sit longer than a broad one, and the person who wrote the table
    | is the person who knows which.
    |
    | An optional 'history' holds the same rates as dated intervals, for documents
    | written today about a supply taxed earlier. The law binds the rate to the tax
    | point rather than to the moment of lookup, so a late invoice, a re-billing or
    | a migration of historic sales must be able to ask for the rate that applied
    | THEN. Without a history that question cannot be asked and every such document
    | takes today's rate:
    |
    | 'history' => [
    |     [
    |         'valid_from' => '2024-01-01',
    |         'valid_to' => '2025-07-01',
    |         'source' => 'Estonian Tax and Customs Board',
    |         'source_version' => '2024-01',
    |         'fetched_at' => '2024-01-02',
    |         'approved_by' => null,
    |         'rates' => ['EE' => ['standard' => 2200, 'reduced' => 900]],
    |     ],
    |     [
    |         'valid_from' => '2025-07-01',
    |         'valid_to' => null,
    |         'source' => 'Estonian Tax and Customs Board',
    |         'source_version' => '2025-07',
    |         'fetched_at' => '2025-07-01',
    |         'rates' => ['EE' => ['standard' => 2400, 'reduced' => 900]],
    |     ],
    | ],
    |
    | Absent, nothing changes: a tax point traveling on the money path is
    | ignored and every sale prices exactly as it does today. Present, a country
    | the history carries is answered from it, and a tax point falling in a gap is
    | refused rather than answered with the nearest rate — a made-up rate with a
    | date on it cannot be told apart from a real one. A country the history says
    | nothing about keeps being priced by the table above, so opting in for one
    | member state does not turn every other into an unknown.
    |
    | Intervals are append-only: an overlapping pair is refused at boot, because
    | one supply cannot have two rates and picking the first match would decide
    | that silently. A rate change appends an interval and closes the previous one.
    |
    */

    'tax_matrix' => null,

    /*
    |--------------------------------------------------------------------------
    | Cross-border consumer sales
    |--------------------------------------------------------------------------
    |
    | Whether the small-turnover threshold applies to you. "threshold_waived"
    | defaults to TRUE, and that does not mean this package declared anything on
    | your behalf — it means no origin-country fallback is applied, which is the
    | direction that never under-charges. An operator who wants the threshold
    | watched turns it off and binds a CrossBorderSalesCounter.
    |
    | Turning it off inside the binding period of a declaration you actually made
    | is refused at boot: it would contradict a filing the revenue office holds,
    | and silently reverting to origin taxation would under-declare in every
    | destination country until somebody noticed. Record when you declared it in
    | "waived_since" so that guard can see it.
    |
    | "warning_levels" are fractions of the threshold at which you want to hear
    | about it, so a registration does not begin on the day it is already needed.
    |
    | This is a sibling of "tax" above, never a child — that key is a scalar, and
    | an array there resolves to no tax mode at all.
    |
    */

    'tax_oss' => [
        'threshold_waived' => EnvSwitch::read(env('BILLING_TAX_OSS_THRESHOLD_WAIVED'), true, 'BILLING_TAX_OSS_THRESHOLD_WAIVED'),
        'waived_since' => env('BILLING_TAX_OSS_WAIVED_SINCE'),

        // How many years a declaration that gave up the threshold binds for. The operator's tax authority
        // sets this term, not the package — it is checked at boot, because discovered at the next sale the
        // fallback is a quiet one and every document issued meanwhile reads as normal while being wrong.
        'binding_years' => is_numeric($taxOssBindingYears = env('BILLING_TAX_OSS_BINDING_YEARS')) && (int) $taxOssBindingYears >= 1 ? (int) $taxOssBindingYears : 2,

        // `required_signals` lived here and decided nothing. The evidence standard is
        // `billing.tax_evidence.required_signals`, which is what the policy gates the sale on; this key was
        // read by exactly one place — the evidence record's own stamp — so setting it changed what a record
        // claimed without changing what was actually required. Both defaulted to 2, which is why nothing
        // looked wrong until somebody configured.
        //
        // Removed rather than aliased: an alias would keep two spellings alive for one idea, and the idea is
        // the thing that was duplicated.
        'warning_levels' => [0.80, 0.95],

        // How long a jurisdiction lets a filed period be corrected. Measured from the due date, not the
        // period end — those are a month apart, and measuring from the wrong one lets through a correction
        // that is already out of time. Past the window the export refuses rather than dropping the line: a
        // correction that vanishes is indistinguishable from one that was never owed.
        'correction_window_years' => is_numeric($correctionWindowYears = env('BILLING_TAX_OSS_CORRECTION_WINDOW_YEARS')) && (int) $correctionWindowYears >= 1 ? (int) $correctionWindowYears : 3,

        // Where a produced return file is put. Null writes nowhere — the record of what was produced is kept
        // either way. The package files nothing with anybody and knows no portal credentials; it hands the
        // operator's accounting a file to check.
        'export_disk' => env('BILLING_TAX_OSS_EXPORT_DISK'),
        'export_path' => env('BILLING_TAX_OSS_EXPORT_PATH', 'tax-returns'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Jurisdiction profile
    |--------------------------------------------------------------------------
    |
    | Which country's obligations the package enforces where it can — today, the
    | points a jurisdiction adds to the marketplace go-live checklist. Null (the
    | default) means none: the checklist then holds only the package's own
    | structural points and whatever you added, and says so rather than reading
    | as an all-clear. Shipped profiles: "de".
    |
    | A jurisdiction the package does not ship is supplied by binding your own
    | Pushery\Billing\Contracts\JurisdictionProfile in the container, which wins
    | over this name. A name that is neither shipped nor bound is refused at boot
    | — a typo here must never produce a checklist that skips everything.
    |
    */

    'tax_profile' => env('BILLING_TAX_PROFILE'),

    /*
    |--------------------------------------------------------------------------
    | Small-business thresholds
    |--------------------------------------------------------------------------
    |
    | Read only behind a jurisdiction profile that has such a threshold. Two
    | knobs, and what is deliberately not a knob is the basis they are computed
    | on: the same percentages against a different basis fire at a completely
    | different moment, which would look like a configuration choice and behave
    | like a different rule.
    |
    | A declaration expires at the next year boundary plus the grace period. The
    | grace is how long somebody has to answer an obligation that arrives on the
    | first day of the year — never a license to treat last year's answer as this
    | year's.
    |
    */

    'tax_small_business' => [
        // The three small-business thresholds, in the currency's minor units. They are jurisdiction values,
        // not code literals: they change with the law, and a number baked into a class would be a time bomb.
        // Read only behind the German jurisdiction profile (billing.tax_profile = 'de'). Defaults are the
        // German § 19 UStG figures as of 2025: 25.000 € prior-year, 100.000 € current-year, and a 25.000 €
        // immediate limit in the founding year (no pro-rata twelfths — abolished in 2025).
        'previous_year_limit' => is_numeric($previousYearLimit = env('BILLING_TAX_SB_PREVIOUS_YEAR_LIMIT')) ? (int) $previousYearLimit : 2_500_000,
        'current_year_limit' => is_numeric($currentYearLimit = env('BILLING_TAX_SB_CURRENT_YEAR_LIMIT')) ? (int) $currentYearLimit : 10_000_000,
        'founding_year_limit' => is_numeric($foundingYearLimit = env('BILLING_TAX_SB_FOUNDING_YEAR_LIMIT')) ? (int) $foundingYearLimit : 2_500_000,

        // A consumer that runs the small-business status by hand may turn off the automatic flip from KU to
        // standard rating. There is deliberately no switch for the opposite direction: a platform count under
        // the limit proves nothing (external turnover exists), so an automatic flip back is never offered.
        // The asymmetry is an invariant, not a default.
        'auto_flip_enabled' => EnvSwitch::read(env('BILLING_TAX_SB_AUTO_FLIP'), true, 'BILLING_TAX_SB_AUTO_FLIP'),

        'warning_levels' => [0.80, 0.95],
        // How long a confirmed small-business registration stands before it is asked again. A registration
        // confirmed once is not confirmed forever — registers change, and a standing resting on a
        // two-year-old lookup rests on nothing.
        'eu_revalidate_after_days' => is_numeric($euRevalidateAfterDays = env('BILLING_TAX_EU_REVALIDATE_AFTER_DAYS')) && (int) $euRevalidateAfterDays >= 1 ? (int) $euRevalidateAfterDays : 365,

        // There is deliberately no switch for whether a declaration expires at the year boundary. One used
        // to be here, read by nobody, and wiring it would have meant offering to turn off the thing that
        // makes the whole area work: a declaration is a statement about a year in progress, so it cannot
        // outlive that year, and an installation that could disable the expiry would carry standings that
        // read as current and are not. The grace period is the only part that is a choice.
        'reattestation' => [
            'grace_days' => is_numeric($reattestationGraceDays = env('BILLING_TAX_REATTEST_GRACE_DAYS')) && (int) $reattestationGraceDays >= 0 ? (int) $reattestationGraceDays : 30,
            // How many days before a declaration runs out its creator is reminded, on top of the notice
            // they get when the year turns and the renewal falls due. Long enough to answer, short enough
            // that the reminder is still about something close.
            'remind_days' => is_numeric($taxReattestRemindDays = env('BILLING_TAX_REATTEST_REMIND_DAYS')) && (int) $taxReattestRemindDays >= 0 ? (int) $taxReattestRemindDays : 14,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Trial
    |--------------------------------------------------------------------------
    |
    | The trial policy — length, kind and whether a card is required — resolved by the TrialPolicy. The
    | package default is no trial; a project opts in here (or per tier under tiers.<key>.trial). Every
    | knob is project-overridable, so nothing hardcodes a trial rule.
    |
    */

    'trial' => [
        // The trial length in days. 0 disables trials. Per-tier override: tiers.<key>.trial.days.
        // Read typed: env() hands back a string, and a value that is no number, or one below zero, keeps the
        // 0 shipped here: no trial.
        'days' => is_numeric($trialDays = env('BILLING_TRIAL_DAYS')) && (int) $trialDays >= 0 ? (int) $trialDays : 0,

        // Which kind of trial to grant: 'none', 'subscription' (part of the subscription, collected at
        // checkout via Stripe trial_period_days) or 'generic' (no subscription — granted by Trials::grant()
        // and unlocking generic_tier). Null derives it: a configured generic_tier implies 'generic',
        // otherwise a positive length implies 'subscription'. Per-tier override: tiers.<key>.trial.mode.
        'mode' => env('BILLING_TRIAL_MODE'),

        // The tier a generic trial unlocks (a trial with no subscription — "try Pro for 14 days, no card").
        // Null disables generic trials: without a tier to unlock there is nothing to grant.
        'generic_tier' => env('BILLING_TRIAL_GENERIC_TIER'),

        // Whether a subscription trial requires a card up front. true collects a payment method at checkout
        // (the charge lands automatically when the trial ends); false lets the owner trial without one
        // (Stripe collects the card only if the trial converts). Per-tier override:
        // tiers.<key>.trial.requires_payment_method.
        'requires_payment_method' => EnvSwitch::read(env('BILLING_TRIAL_REQUIRES_PM'), true, 'BILLING_TRIAL_REQUIRES_PM'),

        // How many days before a trial ends the app-shell banner starts nudging the owner to pick a plan.
        'ending_within_days' => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Company (invoice seller)
    |--------------------------------------------------------------------------
    |
    | Your own details as they appear on invoices — the seller party on an
    | e-invoice (EN 16931 / XRechnung). Fill these in to emit compliant electronic
    | invoices; the seller is the platform itself, so it is configured once here.
    |
    | Each document keeps the seller as it stood when the document was written, so
    | a change here reaches the documents written afterwards. One that names no
    | seller, as a document written by an earlier version of the package does,
    | reads it from here each time: run `billing:invoices:freeze-seller` before you
    | change these values.
    |
    */

    'company' => [
        'name' => env('BILLING_COMPANY_NAME'),
        'vat_id' => env('BILLING_COMPANY_VAT_ID'),
        // The number the tax office registered the company under (EN 16931 BT-32), stated on the invoice, its PDF and
        // both e-invoices. A German invoice states the VAT id or this number (§ 14 (4) no. 2 UStG), so a company without
        // a VAT id sets it. It identifies no seller for BR-CO-26: that takes one of the two numbers below.
        'tax_number' => env('BILLING_COMPANY_TAX_NUMBER'),
        // The number the company is registered under, such as in a commercial register (EN 16931 BT-30), and another
        // number identifying it (BT-29), for a company without a register entry. An e-invoice outside the scope of
        // VAT, for a late fee for instance, names no VAT id, so set one of the two for it to name the seller.
        'registration_number' => env('BILLING_COMPANY_REGISTRATION_NUMBER'),
        'identifier' => env('BILLING_COMPANY_IDENTIFIER'),
        'address' => env('BILLING_COMPANY_ADDRESS'),
        'postcode' => env('BILLING_COMPANY_POSTCODE'),
        'city' => env('BILLING_COMPANY_CITY'),
        'country' => env('BILLING_COMPANY_COUNTRY', 'DE'),
        // The seller electronic address (EN 16931 BT-34) + its scheme (EAS code; "EM" = email).
        // XRechnung 3.0 makes BT-34 mandatory, so an endpoint must always resolve: set this explicitly,
        // or the renderer falls back to a company email ("EM") if configured, else the vat_id above
        // (EAS "9930"). Configure at least one of endpoint_id / email / vat_id, or the e-invoice is rejected.
        'endpoint_id' => env('BILLING_COMPANY_ENDPOINT_ID'),
        'endpoint_scheme' => env('BILLING_COMPANY_ENDPOINT_SCHEME', 'EM'),
        // The seller contact (BT-41 to BT-43). XRechnung requires all three on every document: a contact point
        // such as a department, a telephone number and an email address.
        'contact_name' => env('BILLING_COMPANY_CONTACT_NAME'),
        'contact_phone' => env('BILLING_COMPANY_CONTACT_PHONE'),
        'contact_email' => env('BILLING_COMPANY_CONTACT_EMAIL'),
        // The account a document asks to be paid on by SEPA credit transfer (BT-84, BT-86). XRechnung requires
        // payment instructions on every document, and they are written only when an IBAN is set.
        'iban' => env('BILLING_COMPANY_IBAN'),
        'bic' => env('BILLING_COMPANY_BIC'),
    ],

    /*
    |--------------------------------------------------------------------------
    | SEPA direct debit
    |--------------------------------------------------------------------------
    |
    | Mandates an account holder gives on your own form, and the notice the
    | payer gets before each direct debit the local engine draws.
    |
    | `notice_days` is how many calendar days before a direct debit the payer
    | is told its amount and its day. The SEPA core rulebook sets 14 where
    | nothing else is agreed. The mandate text this package shows agrees the
    | number set here, and the consent keeps it, so a mandate given on your
    | form is announced by the period it was given with. A mandate that a first
    | payment established is announced by this number too: iDEAL, Bancontact
    | and the other bank methods are collected as direct debits afterwards, and
    | a period shorter than 14 days has to be agreed in your terms for them.
    |
    | `mandate_wordings` names the mandate text for payers in each country. The
    | rulebook asks for a language of the payer's country, and a country without
    | an entry gets no mandate on your form. The package ships the German
    | wording; another language is a class of your own implementing
    | \Pushery\Billing\Contracts\SepaMandateWording.
    |
    */

    'direct_debit' => [
        'notice_days' => is_numeric($directDebitNoticeDays = env('BILLING_DIRECT_DEBIT_NOTICE_DAYS')) && (int) $directDebitNoticeDays >= 1 ? (int) $directDebitNoticeDays : 14,

        'mandate_wordings' => [
            'AT' => GermanSepaMandate::class,
            'DE' => GermanSepaMandate::class,
            'LI' => GermanSepaMandate::class,
            'LU' => GermanSepaMandate::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | DATEV export
    |--------------------------------------------------------------------------
    |
    | Numbers for the DATEV "Buchungsstapel" (EXTF) export. These are specific to
    | your chart of accounts and your tax advisor's DATEV setup — confirm the
    | revenue/receivables accounts, the account length and any BU tax key with your
    | Steuerberater before importing. Left empty, the export still produces a
    | structurally-valid file with blank account fields to fill in.
    |
    */

    // Whether a prepayment is taxed when the money arrives rather than as the service is rendered. On a year
    // paid up front the two answers are eleven months apart, and nothing on the documents themselves says
    // which was meant. Some jurisdictions require the first; off by default, because a silent change of tax
    // period is the last thing an upgrade should do.
    /*
    |--------------------------------------------------------------------------
    | Reporting: who falls under a platform reporting duty
    |--------------------------------------------------------------------------
    |
    | Which sellers a platform has to report is decided by the active reporting
    | profile, not by this package. With no such profile bound, nobody is
    | reportable — the only safe default, since guessing would hand personal data
    | to an authority under a statute the package knows nothing about.
    |
    | Where a regime exempts small-scale sales of goods, both edges have to hold
    | at once, and the operators are configurable because the texts disagree at
    | the upper one: the German statute exempts a seller paid "less than" the
    | figure, the directive behind it one who "did not exceed" it, which also
    | covers the seller sitting exactly on it. The defaults follow the German
    | statute. Reporting somebody the law leaves out is its own offense and a
    | data protection breach besides — so "when in doubt, report" is not the
    | careful direction, it is the second mistake.
    |
    | The exemption belongs to the goods branch alone. There is no small-scale
    | relief for commissioned work: three commissions worth a year's rent are
    | reportable, and a thousand standardized downloads are not.
    |
    */

    'reporting' => [
        // How many days before a filing obligation falls due it is announced.
        //
        // The calendar knows the dates; this says how much warning they are worth. Long enough to assemble
        // the figures, short enough that the notice is still about something imminent — a reminder six weeks
        // out is filed away and not seen again.
        //
        // Each obligation is announced once for its date. Two of them share the end-of-January deadline and
        // are announced separately on purpose: different law, different data, and whoever handles the one
        // they thought of must not be able to consider the day dealt with.
        'filing_notice_days' => is_numeric($filingNoticeDays = env('BILLING_FILING_NOTICE_DAYS')) && (int) $filingNoticeDays >= 1 ? (int) $filingNoticeDays : 14,

        'goods_de_minimis' => [
            'max_sales' => is_numeric($maxGoodsSales = env('BILLING_REPORTING_MAX_GOODS_SALES')) ? (int) $maxGoodsSales : 30,
            'sales_operator' => env('BILLING_REPORTING_SALES_OPERATOR', '<'),
            'max_compensation_minor' => is_numeric($maxGoodsCompensation = env('BILLING_REPORTING_MAX_GOODS_COMPENSATION_MINOR')) ? (int) $maxGoodsCompensation : 200000,
            'compensation_operator' => env('BILLING_REPORTING_COMPENSATION_OPERATOR', '<'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | United States regime
    |--------------------------------------------------------------------------
    |
    | Off by default, and the fields it governs are collected anyway. That split
    | is deliberate: a seller's declaration about where they are taxed is given
    | at onboarding or chased a year later from people who have moved or gone
    | quiet, under a filing deadline — and that chase ends in withholding money
    | from sellers who did nothing wrong.
    |
    | Switching this on is what lets anything act on those declarations. Until
    | then the package records them and does nothing else with them.
    |
    | Note what is never stored: the taxpayer identification number itself. It
    | belongs wherever the signed form is kept; a copy here would be a second
    | place to leak it from.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Electronic invoicing
    |--------------------------------------------------------------------------
    |
    | Null asks the active jurisdiction profile, which is where the obligation
    | actually comes from. Unset is not the same as false: a consumer who has
    | never heard of an e-invoicing regime has no opinion, and reading their
    | silence as "no" would mean an operator whose jurisdiction requires it
    | silently does not comply.
    |
    | Set it explicitly to be ahead of your own regime, or deliberately behind
    | it while migrating — reasons the package cannot know.
    |
    */

    'e_invoice' => [
        'always' => env('BILLING_E_INVOICE_ALWAYS'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Invoice documents
    |--------------------------------------------------------------------------
    |
    | Where the issued PDF of an invoice is kept, when you keep one.
    |
    | The package keeps no PDF on its own; `KeptInvoicePdf::keep()` keeps one
    | when you ask. Storage is your decision, with a disk, a retention policy
    | and a bill behind it. A kept file is served instead of a fresh render —
    | and that difference is the whole point: everything under a renderer moves
    | over the years an invoice must stay readable, so a re-render years later
    | resembles the document your customer holds without being it.
    |
    | `pdf_disk` below is the disk `keep()` writes to where the call names no
    | other, and the disk of an invoice whose `pdf_path` your application wrote
    | itself. An invoice that names a disk of its own is read there, whatever
    | this says. Left null — the default — an invoice without its own disk
    | touches none: it is rendered as before.
    |
    | A kept file that is gone, or that no longer matches its checksum, renders
    | too, rather than 404-ing an owner out of their own invoice — but it is
    | logged as an error naming the invoice and the path, because a lost or
    | changed archive file is an incident and the quiet version of it is the
    | expensive one.
    |
    */

    'invoices' => [
        // The prefix on an invoice number the package mints itself: PREFIX-YYYY-0000001. A local engine's
        // invoices carry it, and so does every receipt from the counter. A provider-driven driver's own
        // invoices copy the number its provider already issued.
        'number_prefix' => env('BILLING_INVOICE_NUMBER_PREFIX', 'INV'),
        'pdf_disk' => env('BILLING_INVOICE_PDF_DISK'),
        // The time zone of your books, such as `Europe/Berlin`. The service period and the day of supply of an invoice
        // raised from an order, and the period a payment taken back is named for, are counted in it; left null, in UTC.
        'timezone' => env('BILLING_INVOICE_TIMEZONE'),
        // A note on an invoice to a customer, such as the time they have to object to it: a translation key, read in
        // the language of the document, or the text itself. It is written onto each invoice as it is issued and stays
        // as it was, and the page, the PDF and both e-invoices state it. A correction and a document to a seller carry
        // none. Null means no note. Bind `InvoiceNote` to word it per document.
        'note' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment in person
    |--------------------------------------------------------------------------
    |
    | A sale paid by card at the counter gets its receipt when the provider
    | confirms the payment. Up to and including this gross the receipt is a
    | simplified invoice, which names no buyer. Above it, a buyer at the
    | counter is still anonymous, so the document is a payment record.
    |
    | 25000 is the German small-amount limit of 250 euros (§ 33 UStDV). A
    | seller whose counter is in a country with another limit sets that
    | country's figure here.
    |
    */

    'card_present' => [
        'small_amount_threshold_minor' => is_numeric($cardPresentSmallAmountMinor = env('BILLING_CARD_PRESENT_SMALL_AMOUNT_MINOR')) && (int) $cardPresentSmallAmountMinor >= 0 ? (int) $cardPresentSmallAmountMinor : 25_000,
    ],

    'tax_us' => [
        'enabled' => EnvSwitch::read(env('BILLING_TAX_US_ENABLED'), false, 'BILLING_TAX_US_ENABLED'),

        // How close to a region's limit counts as "approaching it", in basis points of that limit.
        // Waiting for a limit to be crossed is waiting too long: registration takes weeks, the obligation
        // starts at the crossing, and the gap is a stretch of selling into a region unregistered. The right
        // lead time depends on how fast this operator can actually register, which the package cannot know.
        'activation_share_bps' => is_numeric($taxUsActivationShareBps = env('BILLING_TAX_US_ACTIVATION_SHARE_BPS')) && (int) $taxUsActivationShareBps >= 0 ? (int) $taxUsActivationShareBps : 5_000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reporting counters
    |--------------------------------------------------------------------------
    |
    | Which window a reversal reduces: the one it happened in ('reversal_period')
    | or the one it corrects ('original_period').
    |
    | This is a setting because it is genuinely undecided, not because both are
    | equally good. A counter is a record of movements and a movement has a date,
    | which argues for the first. But the tax-booking rule that puts a correction
    | in the month it happened answers a different question from a count, and
    | applying it here by reflex is a known way to get this wrong.
    |
    | What hangs on it: a creator just under a threshold whose crossing sale is
    | later refunded. Attributed to the reversal period the crossing stands and
    | the documents issued after it stay correct. Attributed to the original
    | period the year's figure is clean — but unless a crossing that has already
    | happened is explicitly kept, every document issued after it becomes
    | retrospectively wrong at once. The second option is only safe together with
    | that rule, which is the other half of the same decision and is not built.
    |
    | The shipped value is what the package has always done. Changing it is a
    | deliberate act, and the reason it is a key rather than a constant is so the
    | act is visible.
    |
    */

    // Which window a reversal reduces — the one it happened in, or the one it corrects.
    //
    // Read by both counters on this seam, and that is the point of it living here rather than in either of
    // them: the threshold figure and the reporting figure must agree about WHERE a reversal belongs. They
    // still disagree about its size, which is why there are two of them.
    //
    // The default is 'original_period': a reversal reduces the period of the document it corrects. What hangs
    // on it: a creator just under the small-business limit whose December sale tips them over, refunded in
    // February. On 'reversal_period' the crossing stands and the settlements issued in between stay correct,
    // while the year's figure includes turnover that was undone. On 'original_period' the year is clean — and
    // unless a crossing that has already happened is explicitly kept, the tax stated in between becomes
    // retrospectively unlawful across every one of those documents at once.
    //
    // 'original_period' is only safe because the other half of this default also holds: a crossing that has
    // already happened is final. `SmallBusinessAutoFlip` only ever flips forward, so the two figures
    // disagree on purpose — the year reads clean while the breach keeps its date. Setting this
    // back to 'reversal_period' is supported and changes only which window a reversal reduces; what must
    // never happen is the clean year without the finality rule.
    //
    // An unreadable value is refused rather than defaulted: both answers are defensible, so neither is a
    // safe reading of a value somebody mistyped.
    'tax_counters' => [
        'reversal_attribution' => env('BILLING_TAX_COUNTER_REVERSAL_ATTRIBUTION', 'original_period'),

        // Buyer gross per subdivision of a destination country — the early warning for an obligation that
        // is reached per state rather than nationally.
        //
        // Off by default, and the opposite default from the reporting counter on purpose. That one is on
        // because it is what the package has always done; this one is new, most installations have no
        // subdivision-level obligation anywhere, and a counter nobody needs is a column nobody reads.
        //
        // A sibling of `dac7`, never a child of `billing.tax_profile` — that key is a scalar, and a child
        // under it breaks every reader that takes the profile name as a string.
        //
        // Independent of the other two switches in both directions: turning this on does not start the
        // reporting counter, and turning the reporting counter off does not stop this. They answer
        // different questions about different parties and share nothing but a config section.
        //
        // It is also independent of any geoblock. A counter that started when a market opened would produce
        // its first useful figure after the first year that could have breached a threshold — which is the
        // year it exists for.
        'us_state_gmv' => [
            'enabled' => EnvSwitch::read(env('BILLING_TAX_COUNTER_US_STATE_GMV'), false, 'BILLING_TAX_COUNTER_US_STATE_GMV'),
        ],

        // The reporting counter, and whether this installation is in a regime that has one at all.
        //
        // On by default, because the default is what the package has always done and a switch that changes
        // behavior on upgrade is not a switch, it is a surprise. A platform outside the EU turns it off and
        // stops carrying a counter for a duty it does not have.
        //
        // Off means refused, not zero. Asking a disabled counter for a quarter's figure raises rather than
        // answering nothing — a zero is a real reporting answer ("this seller received nothing"), and it is
        // the one that gets filed. Handing back the same value for "nothing arrived" and "nobody is
        // counting" is how a return goes out stating that every seller earned nothing, with no error
        // anywhere and every figure internally consistent.
        //
        // It gates the reporting basis alone. The section 19 threshold counter is a different question on a
        // different basis — whether a creator is still a small business — and it keeps running while this
        // is off.
        'dac7' => [
            'enabled' => EnvSwitch::read(env('BILLING_TAX_COUNTER_DAC7_ENABLED'), true, 'BILLING_TAX_COUNTER_DAC7_ENABLED'),
        ],
    ],

    // When the tax on a period falls due: when the service was rendered, or when the money arrived.
    //
    // In Germany these are Soll-Versteuerung (accrual, the default here) and Ist-Versteuerung (receipt),
    // and those words appear nowhere else in this package. They are written down here because an operator
    // who has one of them knows it by its German name and would otherwise never find this switch -- the
    // key says "tax point", the notice from their tax office says "Ist-Versteuerung", and nothing
    // connected the two.
    //
    // Off is the statutory default, not a preference. Accrual is the normal case (§ 16 Abs. 1 S. 1 UStG).
    // Receipt taxation exists only on application and approval by the tax office (§ 20 UStG) -- nobody
    // has it by accident, and anybody who has it holds a notice saying so. If you are not sure, you do
    // not have it.
    //
    // Who may apply, as an orientation and not as advice -- § 20 Abs. 1 UStG, four alternatives:
    //
    //   1. prior-year turnover of not more than 800,000 EUR
    //   2. exempt from bookkeeping obligations under § 148 AO
    //   3. income from a freelance profession under § 18 Abs. 1 Nr. 1 EStG -- no turnover ceiling,
    //      as long as no books are kept. Keeping them voluntarily forfeits this route
    //   4. a public-law entity without a bookkeeping obligation
    //
    // Which legal forms usually land where, for the same orientation:
    //
    //   sole trader / partnership on a cash-basis P&L, under the ceiling ... usually receipt
    //   freelance professional ...................................... usually receipt, via alternative 3
    //   GmbH / UG / AG ............................................. usually accrual -- but not always:
    //       a corporation is a merchant by form (§ 6 HGB) and therefore keeps books, so alternative 2 is
    //       closed to it. Alternative 1 is not. A corporation under 800,000 EUR can be granted receipt
    //       taxation, and that is regularly believed to be impossible
    //   over the ceiling and obliged to keep books ................. accrual, with no route open
    //
    // The 800,000 figure was raised from 600,000 with effect from 2024-01-01. An older source names the
    // old one, and the difference decides exactly the cases in between. Read the current § 20 UStG rather
    // than this comment: verified against gesetze-im-internet.de on 2026-09-17, which is a date, not a
    // guarantee.
    //
    // It is a per-taxpayer election, not a property of a country. Two operators in the same
    // jurisdiction differ, so this cannot be derived from a locale, a currency or a tax profile -- it is
    // declared, once, by the operator who holds the notice.
    //
    // And it is not a setting to try out. It moves which period a transaction is taxed in, and a
    // document number's year is frozen the moment it is drawn. Changing it after documents exist does not
    // adjust them.
    'tax_point_on_receipt' => EnvSwitch::read(env('BILLING_TAX_POINT_ON_RECEIPT'), false, 'BILLING_TAX_POINT_ON_RECEIPT'),

    // The countries that tax a supply at the rate in force when it is carried out rather than on its tax point. A
    // period is carried out on its last day, so there a period that spans a change of rate carries the rate of its last
    // day, while its tax still arises on the tax point. Germany does (§ 27 Abs. 1 UStG), and so do Austria and Romania.
    // It matters only where `tax_matrix.history` dates the rates; `billing:tax-rates:corrections` names the periods a
    // rate learned after they were invoiced changes.
    'tax_rate_at_execution' => ['DE', 'AT', 'RO'],

    // Whether `billing:rates:probe` may reach the public source that publishes VAT rates.
    //
    // Off by default, and that default is the point: a package should not contact a public service because
    // it happened to be installed. A bare checkout, a fork and every CI run that did not intend this stay
    // silent. Turn it on where the probe is actually wanted — a nightly job, never the push gate, because a
    // network-dependent check in the push gate goes red on the first DNS hiccup and gets disabled.
    'tax_rate_probe' => [
        'enabled' => EnvSwitch::read(env('BILLING_RATE_PROBE'), false, 'BILLING_RATE_PROBE'),

        // Where `billing:tax-rates:check` writes its proposal. Null means beside the shipped snapshot, so the
        // two share a dating convention and can be diffed side by side.
        //
        // Worth setting when the installed package is read-only, or when the next release would take the
        // file with it. A proposal is meant to be reviewed by a person, which can be days later.
        'proposal_path' => env('BILLING_RATE_PROPOSAL_PATH'),
    ],

    // Locally held exchange rates. Off by default, and the default is a refusal rather than a silence: with
    // this off the bound ExchangeRateSource answers every conversion by saying the package ships no rates
    // and what to do about it.
    //
    // Two reasons it is opt-in rather than on by default. A single-currency install never converts, so it would
    // carry a table and a schedule it never reads. And turning it on means outbound connections on a
    // schedule -- a package that dials out of somebody else's application unasked is an unpleasant surprise,
    // however good its reasons.
    //
    // What it does not do is ship rates. The table starts empty and is filled by the importers, from the
    // publishers, into the consumer's own database. Which rate is the correct one is jurisdiction knowledge
    // and the rules contradict each other across jurisdictions, so a package-level default would be wrong
    // for somebody by law rather than by oversight. See the ExchangeRateBasis enum for the three rules.
    'tax_exchange_rates' => [
        'enabled' => EnvSwitch::read(env('BILLING_EXCHANGE_RATES'), false, 'BILLING_EXCHANGE_RATES'),

        // Which currencies `billing:exchange-rates:import` fetches from the central bank, as the bank names
        // them. Empty by default, so the switch above alone still contacts nobody: turning the store on and
        // deciding which currencies you actually settle in are two separate acts, and a package that
        // guessed the second would dial out for currencies nobody sells in.
        //
        // Rates are stored in the direction the bank publishes — euro to each of these — and never turned
        // around, so list the currencies you receive money in rather than the ones you report in.
        'currencies' => [],

        // How many days old the newest imported rate may be before `billing:doctor` calls the series out.
        //
        // Three, deliberately well under the fourteen at which the lookup gives up and a document cannot be
        // issued: three days is two missed daily imports plus a weekend, which is a warning, while fourteen
        // is the incident. The forward window stays the ceiling — a value above it would let the diagnostic
        // stay green while the money path is already refusing documents, so the lower of the two applies.
        'max_age_days' => 3,

        // How far back a scheduled import re-fetches. Deliberately more than a day: a publisher revises, a
        // run gets missed, a machine sleeps through a night. Re-importing is idempotent, so the only cost of
        // an overlap is a few rows rewritten with the same figures — while a window of exactly one day turns
        // any missed run into a permanent hole in the series.
        'lookback_days' => is_numeric($rateLookbackDays = env('BILLING_EXCHANGE_RATES_LOOKBACK_DAYS')) && (int) $rateLookbackDays >= 1 ? (int) $rateLookbackDays : 10,
    ],

    'datev' => [
        'consultant' => env('BILLING_DATEV_CONSULTANT'),
        'client' => env('BILLING_DATEV_CLIENT'),
        'account_length' => is_numeric($datevAccountLength = env('BILLING_DATEV_ACCOUNT_LENGTH')) && (int) $datevAccountLength >= 4 ? (int) $datevAccountLength : 4,
        // The first day of the business year, as MM-DD. The batch header names where the business year begins,
        // and a business year that does not begin on 1 January needs it set, or the header names the wrong one.
        'business_year_start' => env('BILLING_DATEV_BUSINESS_YEAR_START', '01-01'),

        // Single-seller accounts: the revenue account (Gegenkonto) and the customer/receivables account
        // (Konto) every invoice books to when no chart of accounts is selected below. This is the shipped
        // default and its output is byte-for-byte unchanged.
        'revenue_account' => env('BILLING_DATEV_REVENUE_ACCOUNT'),
        'customer_account' => env('BILLING_DATEV_CUSTOMER_ACCOUNT'),

        // The chart of accounts whose per-transaction map below is active: 'skr03', 'skr04', or null. Null
        // (the default) uses the single-seller accounts above — the export is byte-identical. Selecting a
        // chart only changes the VALUES resolved per transaction, never the export's structure or field order.
        // The account numbers are German-accountant defaults (SKR03/SKR04) confirmed with the tax advisor,
        // not values the package invents; a consumer with a different frame overrides them here — no code
        // change. These are read only behind the German jurisdiction profile (billing.tax_profile = 'de');
        // a consumer elsewhere runs an empty set and the DATEV export is not used.
        //
        // Each account is [account, automatic]. An "automatic" account (Automatikkonto) derives its VAT from
        // the posting itself, so a BU-Schlüssel is never set alongside it — doing so cancels the automatic
        // derivation and is the classic import error.
        'chart' => env('BILLING_DATEV_CHART'),

        // How merchant payables appear in the books. 'collective' (the default) books every merchant against
        // the one creator-liabilities account and leaves the per-merchant detail to this package's own
        // sub-ledger — the arrangement that stays workable at any number of merchants, because an accounting
        // firm's master data does not fill with rows nobody there will ever open. 'individual' gives each
        // merchant their own account from `range_start` upward, for the installation whose accountant expects
        // open items per creditor. The booking logic is identical either way; only the account the payable
        // side resolves to changes. Switching an install that has already booked is a documented migration,
        // not a flag flip: earlier bookings keep pointing at the account they were made against.
        'person_accounts' => [
            'mode' => env('BILLING_DATEV_PERSON_ACCOUNTS', 'collective'),
            'range_start' => is_numeric($datevCreditorRangeStart = env('BILLING_DATEV_CREDITOR_RANGE_START')) && (int) $datevCreditorRangeStart >= 1 ? (int) $datevCreditorRangeStart : 70000,
        ],

        'accounts' => [
            'skr03' => [
                'fan_revenue_standard' => ['account' => '8400', 'automatic' => true],
                'fan_revenue_reduced' => ['account' => '8300', 'automatic' => true],
                // A service to a business in another member state, whose tax the recipient owes, and one to a
                // business outside the union, which is not taxable here. Neither may land on 8400: that is an
                // automatic account, and it would derive German tax from a posting that carries none. The
                // reverse-charge booking also names the recipient's VAT id, which the recapitulative
                // statement is read from.
                'fan_revenue_eu_reverse_charge' => ['account' => '8336', 'automatic' => true],
                'fan_revenue_third_country' => ['account' => '8338', 'automatic' => true],
                // The platform's own sale of goods, in a sale it is treated as making itself. Taxed at home it books
                // to the same Automatikkonten as any other sale at its rate; the cases are separate so an accountant
                // can keep goods and services apart. Declared in the Union scheme it books per destination country,
                // like the services below, from the ranges DATEV reserves for supplies taxable in another member
                // state: 8320 to 8329 here, 4320 to 4329 in SKR04. The import scheme's sales
                // (`import_scheme_goods_revenue`, per country) and the seller's exempt supply to the platform under
                // § 4 Nr. 4c UStG (`deemed_supply_input_exempt`) have no account that could be confirmed, so they
                // ship unmapped and are refused by name until the operator configures one.
                'goods_revenue_standard' => ['account' => '8400', 'automatic' => true],
                'goods_revenue_reduced' => ['account' => '8300', 'automatic' => true],
                'oss_goods_revenue' => [],
                'commission_revenue' => ['account' => '8510', 'automatic' => true],
                'creator_input_de_standard' => ['account' => '3106', 'automatic' => true],
                'creator_input_exempt' => ['account' => '3109', 'automatic' => false],
                'creator_input_eu_reverse_charge' => ['account' => '3123', 'automatic' => true],
                'creator_input_third_country_reverse_charge' => ['account' => '3125', 'automatic' => true],
                'creator_input_eu_reverse_charge_reduced' => ['account' => '3113', 'automatic' => true],
                'creator_input_third_country_reverse_charge_reduced' => ['account' => '3115', 'automatic' => true],
                // The PSP fee is a §13b input (an Irish supplier's service), booked like an EU input — not a
                // money-transfer/bank-charge account. Getting this wrong is the classic audit finding.
                'psp_fee' => ['account' => '3123', 'automatic' => true],
                'money_transit' => ['account' => '1360', 'automatic' => false],
                'creator_liabilities' => ['account' => '1705', 'automatic' => false],
                'voucher_liabilities' => ['account' => '1706', 'automatic' => false],
                // `referral_rewards`, the account a referral reward is booked from against the voucher
                // liabilities, ships unmapped in both charts. Whether the reward carries input tax depends on the
                // referrer and their invoice, which only the accountant sees, so a reward is refused by name
                // until the operator configures one.
                'transit_items' => ['account' => '1590', 'automatic' => false],
                'other_income' => ['account' => '2709', 'automatic' => false],
                // The realized currency difference between collecting a sale and paying it out. Its own
                // pair of accounts rather than a net figure on one, because a chart that nets gains against
                // losses cannot answer what either was — and neither carries VAT, so both are non-automatic.
                'exchange_gain' => ['account' => '2660', 'automatic' => false],
                'exchange_loss' => ['account' => '2150', 'automatic' => false],
                // OSS revenue is a block resolved per destination country — no default, since each consumer's
                // OSS registration differs. Configure one account per activated country here.
                'oss_revenue' => [],
            ],
            'skr04' => [
                'fan_revenue_standard' => ['account' => '4400', 'automatic' => true],
                'fan_revenue_reduced' => ['account' => '4300', 'automatic' => true],
                'fan_revenue_eu_reverse_charge' => ['account' => '4336', 'automatic' => true],
                'fan_revenue_third_country' => ['account' => '4338', 'automatic' => true],
                'goods_revenue_standard' => ['account' => '4400', 'automatic' => true],
                'goods_revenue_reduced' => ['account' => '4300', 'automatic' => true],
                'oss_goods_revenue' => [],
                'commission_revenue' => ['account' => '4510', 'automatic' => true],
                'creator_input_de_standard' => ['account' => '5906', 'automatic' => true],
                'creator_input_exempt' => ['account' => '5909', 'automatic' => false],
                'creator_input_eu_reverse_charge' => ['account' => '5923', 'automatic' => true],
                'creator_input_third_country_reverse_charge' => ['account' => '5925', 'automatic' => true],
                'creator_input_eu_reverse_charge_reduced' => ['account' => '5913', 'automatic' => true],
                'creator_input_third_country_reverse_charge_reduced' => ['account' => '5915', 'automatic' => true],
                'psp_fee' => ['account' => '5923', 'automatic' => true],
                'money_transit' => ['account' => '1460', 'automatic' => false],
                'creator_liabilities' => ['account' => '3505', 'automatic' => false],
                'voucher_liabilities' => ['account' => '3506', 'automatic' => false],
                'transit_items' => ['account' => '1370', 'automatic' => false],
                'other_income' => ['account' => '4830', 'automatic' => false],
                'exchange_gain' => ['account' => '4840', 'automatic' => false],
                'exchange_loss' => ['account' => '6880', 'automatic' => false],
                'oss_revenue' => [],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Marketplace (multi-merchant)
    |--------------------------------------------------------------------------
    |
    | The optional multi-merchant marketplace surface (Stripe Connect). Off by
    | default: with `enabled` false the whole marketplace path is unreachable and
    | the single-merchant behavior is byte-identical.
    |
    | `seller_of_record` names who the seller is to the buyer, per sale — a
    | liability/VAT decision the package never makes for you, only enforces. It
    | turns on what is sold: an electronically-supplied service falls under the
    | Art. 9a deemed-supplier presumption (the platform is the seller by law;
    | Art. 9a VAT-IR (EU) 282/2011, CJEU C-695/20), physical goods do not. Pick a
    | default, whitelist the postures you have opted into, and — only for a genuine
    | non-electronic / hands-off case — assert the Art. 9a rebuttal to unlock the
    | `seller_of_record` posture. See the posture guide before changing these.
    |
    */

    // The countries this platform is registered in, and therefore may sell into.
    //
    // Absent by default, which means no gate at all: a market check that defaulted to closed would stop
    // every existing install at its next sale, having been asked for nothing. That is an outage, not a
    // guard. Configure the map and the gate becomes fail-closed within itself — anything not explicitly
    // `open` is refused, including a country the evidence could not resolve, because not knowing where a
    // buyer is is the clearest reason not to sell rather than a reason to guess.
    //
    // Each entry is an ISO 3166-1 alpha-2 code mapped to `open` (registered, sales allowed), `planned` (on
    // the roadmap, still refused) or `blocked`. Three states rather than two so a reader can tell an
    // intention from a decision — a planned market silently read as closed for good is how an opening gets
    // forgotten.
    //
    // A market opened here that the local rates cannot price refuses the boot. That combination is the
    // dangerous one precisely because neither half looks wrong: the market is open, the calculator answers,
    // and the answer is zero.
    //
    // Note the key: a sibling of `billing.tax`, never a child of it. `billing.tax` is a scalar read in four
    // places, and nesting under it would turn it into an array — the tax calculator would fall through to
    // its no-tax branch and the guard behind it would return early, producing 0% on every invoice with no
    // error anywhere.
    // How the buyer's country is established, and how contradicting signals are settled.
    //
    // Three sources speak at the moment of sale and nowhere else: what the buyer said, where their payment
    // instrument is issued, and where the connection appeared to be. None can be reconstructed afterwards —
    // the raw address is discarded as soon as it has become a country — so a sale that did not record them
    // has no evidence of where it happened and no way to obtain any later.
    //
    // `required_signals` is how many must name a country before a sale can rest on them. The legal answer
    // depends on turnover — one below a threshold, two non-contradicting above it — so the package ships the
    // stricter setting: too much evidence costs a checkout question, too little costs a defensible position.
    // Who the application sells to: `business_and_consumer` (the default) or `business_only`. It decides whether the
    // consumer rules apply at all. With `business_only` every customer is treated as a business: the checkout asks
    // no customer type, the consumer-rights regime below stays off whatever its profile says, and an annual
    // subscription renews for another year. That holds where the application states the restriction clearly and has
    // it confirmed at the order button, and `CustomerDeclarations` keeps that confirmation with its wording. With
    // `business_and_consumer` each customer declares which they are, and one who declares nothing is a consumer.
    // Any other value is refused with an `InvalidBillingConfig` at the first question it answers.
    'audience' => env('BILLING_AUDIENCE', 'business_and_consumer'),

    // Consumer-withdrawal rights (a digital work's 14-day right and how it extinguishes). This is
    // consumer law, not tax law, and the two do not move together — an operator can run one country's VAT
    // and another's consumer regime — so it is its own profile and not tied to the marketplace switch: a
    // single seller in Germany needs it just as much. Off by default (`profile` null): no extra checkout
    // step, no changed receipt, byte-identical. Set a profile and the gate becomes fail-closed — a work
    // whose right extinguishes on delivery is not provided until the buyer's double consent is recorded.
    //
    // Unset, empty and `false` all mean off. `de` selects the German reading the package ships; a name of
    // your own needs readings of your own bound for `ConsumerWithdrawalPolicy` and `ConformityUpdatePolicy`.
    // Any other value is refused with an `InvalidBillingConfig` at the first question the regime is asked.
    'consumer_rights' => [
        'profile' => env('BILLING_CONSUMER_RIGHTS_PROFILE'),
        // There is deliberately no withdrawal-window length here, and the reason is no longer that one
        // cannot be computed — it is that the length is not a setting. Which sales have a window at all,
        // and how long it runs, are a jurisdiction's reading: the profile answers both through
        // `StatesWithdrawalWindow`, and a number in this file would either duplicate it or contradict it.
        //
        // The window is measured from provision and frozen onto the grant as
        // `billing_access_grants.withdrawal_window_ends_at`. Provision, not purchase and not payment: for a
        // pre-ordered work those are three different days, and a window anchored to the sale would have
        // expired before the buyer could open anything.

        // How long a seller owes conformity updates on a sale — defect fixes, security fixes, staying
        // compatible. A different axis from what the creator sells: `content_ownership.default_update_policy`
        // governs new editions and added material, which may be withheld, while this governs what is owed
        // afterwards regardless.
        //
        // Ships empty, and empty is not an oversight. The obligation runs for as long as a buyer may
        // reasonably expect, "reasonably" is a judgment about a kind of product, and no statute states a
        // number — so a package that shipped one would be inventing a legal answer and hiding it in a
        // library. Empty means no end has been established, and updates keep flowing: the direction that
        // cannot harm a buyer. Set it once you have taken advice for your product class.
        'conformity_update_period_days' => is_numeric($conformityUpdatePeriodDays = env('BILLING_CONFORMITY_UPDATE_PERIOD_DAYS')) && (int) $conformityUpdatePeriodDays >= 0 ? (int) $conformityUpdatePeriodDays : null,

        // Whether a buyer can validly agree to give up that obligation at all in your jurisdiction.
        //
        // There is deliberately no operator-wide off switch for conformity updates — that is exactly the
        // blanket arrangement the law refuses to recognize, and offering it as a setting would let a legal
        // obligation be configured away. This flag does not switch anything off: it only makes a
        // grant-by-grant waiver possible, and recording one still needs a reference to an actual agreement
        // made separately and before the contract. A flag in a file cannot produce a declaration.
        //
        // Off, because whether security fixes can be waived at all is genuinely disputed. Turning it on is
        // your decision, taken on your own advice.
        'allow_conformity_waiver' => EnvSwitch::read(env('BILLING_ALLOW_CONFORMITY_WAIVER'), false, 'BILLING_ALLOW_CONFORMITY_WAIVER'),

        // The time zone a declaration through the cancellation button or the withdrawal function states the moment
        // it arrived in, on the confirmation and on every saved copy. The moment decides whether the declaration was in
        // time, and a receipt time that shifts with whoever reads it is not one time, so the zone is named beside it.
        // The zone of the business that receives the declaration; a value that names no zone states the moment in UTC.
        'declaration_timezone' => env('BILLING_DECLARATION_TIMEZONE', 'Europe/Berlin'),

        // A route of your own that shows the receipt of a declaration, given its token as the route's one parameter.
        // Name that parameter `{token}`: the link opens the receipt for whoever holds it and does not expire, and the
        // recorders that mask a secret in a path, a page-view tracker or an error tracker, look for that name. When it
        // is set, the confirmation mail links to it; the package draws no receipt page of its own.
        'declaration_receipt_route' => env('BILLING_DECLARATION_RECEIPT_ROUTE'),

        // An address of yours that hears of every declaration through the cancellation button or the withdrawal
        // function that waits for a person: one made without signing in, an extraordinary cancellation, one for a date
        // of its own, one naming a contract the person does not hold, and one the provider could not carry out. The
        // mail repeats the declaration line by line, says why it waits, and answers to the person who made it. Unset,
        // nobody is told.
        'declaration_review_address' => env('BILLING_DECLARATION_REVIEW_ADDRESS'),

        // A route of yours whose page mounts `<livewire:billing.declarations-awaiting-review />`, for the button of the
        // mail above. Unset, the button goes to the admin console where it is mounted, and the mail has none otherwise.
        'declaration_review_route' => env('BILLING_DECLARATION_REVIEW_ROUTE'),

        // A view of your own with your part of the contract confirmation German law asks for on a distance contract:
        // your identity and address, the price and the terms of the plan, your withdrawal notice with the model
        // withdrawal form. With a consumer profile and this view, the package sends the confirmation as a
        // subscription with the platform begins, before the service does. It writes the tier, the day and the
        // buyer's declarations, and renders your view below them with `$owner` and a `ContractConfirmation` as
        // `$contract`. The mail is Markdown, so set a value of the buyer or the catalog with `$asText($value)`, which
        // the view gets as well: `{{ }}` alone would keep its Markdown. Unset, no confirmation goes out.
        'contract_confirmation_view' => env('BILLING_CONTRACT_CONFIRMATION_VIEW'),
    ],

    // What model calls cost, and the daily caps on it (see the AI costs page of the documentation).
    //
    // `rates` is the price list, keyed by model id and read by array access, because a model id carries dots. Each
    // model holds one entry or a list of entries with a `valid_from` date, priced per million tokens as decimal
    // strings: `input` and `output` always, `cache_read`, `cache_write` and `reasoning` where the provider prices them
    // apart (they fall back to the input and the output price). An entry may name its `currency`; otherwise `currency`
    // below applies.
    //
    //     'gpt-5.4-mini' => [
    //         ['valid_from' => '2026-01-01', 'input' => '0.25', 'output' => '2.00', 'cache_read' => '0.025'],
    //     ],
    //
    // `daily_caps` caps what one provider's calls may cost per UTC day, against the margin, keyed by provider name;
    // `owner_daily_cap` caps what one owner's calls may cost per day, against abuse. Both are decimal strings in
    // `currency`; a provider or an owner without a cap is counted and never refused.
    'ai' => [
        'currency' => 'USD',
        'rates' => [],
        'daily_caps' => [],
        'owner_daily_cap' => null,
    ],

    'tax_evidence' => [
        'required_signals' => is_numeric($taxEvidenceSignals = env('BILLING_TAX_EVIDENCE_SIGNALS')) && (int) $taxEvidenceSignals >= 1 ? (int) $taxEvidenceSignals : 2,

        // Whether a sale's subdivision -- a US state -- is recorded alongside its country.
        //
        // On, and the reason it is on is that it cannot be turned on retroactively. A US sales-tax nexus is
        // measured per state over a rolling window, so the question "have we crossed the threshold in Texas"
        // can only be answered from history -- and the evidence is written once at the sale, with the raw IP
        // deliberately discarded. A state not captured then is gone. A counter built afterwards could only
        // fill an `unknown` bucket while looking as though it worked, and a nexus warning that starts
        // counting when the market opens warns after the threshold instead of before it.
        //
        // It changes nothing you did not already supply. The package has no input finer than the country and
        // does not go looking for one: if your signals carry no subdivision, nothing is written. And it is
        // recorded only for the countries below, only from the sources that named that country, only when
        // they agree, and only as the ISO 3166-2 suffix -- never a postcode, a city or a coordinate.
        //
        // Turn it off where your reading of data minimization differs. The rest of the evidence is
        // untouched, and a state counter then runs on `unknown` rather than on a guess.
        'collect_subdivision' => EnvSwitch::read(env('BILLING_TAX_EVIDENCE_SUBDIVISION'), true, 'BILLING_TAX_EVIDENCE_SUBDIVISION'),

        // Which countries' subdivisions are worth recording at all.
        //
        // A list rather than "everywhere one exists", because almost every country has subdivisions and
        // almost none of them decide anything this package is asked about. The US is here because its sales
        // tax is administered per state and the registration duty follows a per-state threshold; adding a
        // country here should follow the same test -- a question the subdivision actually answers.
        'subdivision_countries' => ['US'],
    ],

    'tax_markets' => null,

    // Content ownership: what a buyer owns, as opposed to what their plan lets them do.
    //
    // Two questions that sound alike and are not. The licensing side (`config/license.php`, reached through
    // the License contract) answers "what may this owner DO right now", and its answer changes the moment
    // their tier does. This answers "what did this person buy, and is it still theirs" — a fact that
    // outlives the plan, the creator's account, and the work's own publication.
    //
    // Off by default, and off is fail-closed rather than merely unused. With the switch off the read seam
    // resolves to a reader that answers no to everything — an answer, not a resolution error, so "off" and
    // "miswired" stay distinguishable at the call site. The three effects that would otherwise write or
    // withdraw a grant (a completed purchase, a refund, a chargeback) read this key first and return before
    // touching anything.
    //
    // So turning it on is what makes the register exist for an installation, and turning it off is a
    // guarantee about behavior rather than an absence of code.
    //
    // Naming — worth reading once. The key is not `billing.entitlements.enabled`, because entitlements are not
    // this package's: this file's header says "keep entitlements in license.php", and billing never reads
    // `config('license.*')`. So the key is named after what it actually gates. A key
    // that re-imported the word would guarantee that somebody eventually reads a tier check as proof of
    // ownership, which is the one confusion the whole separation exists to prevent.
    'content_ownership' => [
        'enabled' => EnvSwitch::read(env('BILLING_CONTENT_OWNERSHIP_ENABLED'), false, 'BILLING_CONTENT_OWNERSHIP_ENABLED'),

        // What a sale promises about later versions when neither the work nor the merchant says otherwise.
        // One of: latest, latest_with_revisions, windowed, frozen.
        //
        // This is the enrichment axis — new editions, added material — and it is the creator's to choose. It
        // is not the conformity axis: a defect fix or a security patch is owed regardless of what stands
        // here, which is why there is no value that switches those off.
        //
        // A misspelled value is refused at first use rather than defaulted. Falling back to `latest` would
        // promise free updates forever on every sale the install ever makes — the most expensive possible
        // reading of a typo, and one nothing else would surface.
        'default_update_policy' => env('BILLING_DEFAULT_UPDATE_POLICY', 'latest'),

        // Whether a work added to a bundle later reaches people who bought the bundle earlier.
        //
        // Off, because a bundle is normally what it was on the day it was bought. Bundle grants are
        // materialized at purchase, so off costs nothing to enforce -- a work added next month has no
        // row for an earlier buyer, and there is nothing to remember to switch off. On, a repeat call for the
        // same buyer tops up what has since been added.
        'bundle_additive_default' => EnvSwitch::read(env('BILLING_BUNDLE_ADDITIVE_DEFAULT'), false, 'BILLING_BUNDLE_ADDITIVE_DEFAULT'),

        // Whether a refund also ends access to the work.
        //
        // On, but genuinely switchable, because both answers are somebody's deliberate policy. Leaving access
        // in place after a goodwill refund is common and often the point -- the work has already been read, so
        // taking it back costs nothing to skip and turns a recovered customer into an angry one. Ending it is
        // right where the refund was a return rather than a gesture.
        'revoke_on_refund' => EnvSwitch::read(env('BILLING_REVOKE_ON_REFUND'), true, 'BILLING_REVOKE_ON_REFUND'),

        // The same question for a lost dispute, and a different situation: a chargeback is involuntary,
        // decided by somebody else, and the money is already gone. There is no version of it where the
        // platform chose to give the work away, which is why the shipped answer is to end access.
        'revoke_on_chargeback' => EnvSwitch::read(env('BILLING_REVOKE_ON_CHARGEBACK'), true, 'BILLING_REVOKE_ON_CHARGEBACK'),

        // Whether access a chargeback ended comes back when the bank takes the chargeback back. On, because the
        // customer has paid after all. Only a grant the chargeback revoked returns; one that ended for another
        // reason stays revoked. Off where somebody should look before access returns.
        'restore_on_chargeback_reversal' => EnvSwitch::read(env('BILLING_RESTORE_ON_CHARGEBACK_REVERSAL'), true, 'BILLING_RESTORE_ON_CHARGEBACK_REVERSAL'),
    ],

    // Multi-merchant: a buyer pays this platform, and the money is destined for somebody else.
    //
    // Off by default, and "off" means absent rather than neutral. With `enabled` false, no routing field
    // is ever assembled, no marketplace table is read, and a single-seller install is byte-for-byte what
    // it would be if this section had never been written. That promise is what every option below is
    // measured against, and it is why the switch exists instead of a set of individually harmless
    // defaults that add up to a second code path nobody asked for.
    //
    // The flag alone does not route money, and that is deliberate. The marketplace path hangs off an
    // optional driver contract (`RoutesMoney`, which supplies a `MarketplaceRails`). A driver that does
    // not implement it has no rails to route through, so no configuration here can push a payment at a
    // connected account it cannot reach. A driver that is handed a routing it cannot serve must throw
    // rather than complete the payment unrouted: silently ignoring one settles the whole amount on the
    // platform account and the merchant is never paid, with nothing in the result saying so.
    //
    // Of the drivers this package ships, the marketplace runs on the Stripe driver only. The Mollie
    // driver does not implement `RoutesMoney`, so switching this on while `billing.default` is `mollie`
    // refuses to boot with `MarketplaceUnsupported` instead of settling every sale on the platform.
    //
    // The settings below are not one feature. They fall into three groups, and the middle one is the
    // reason this block is long:
    //
    //   - the money flow — `charge_type`, `fee`, `buyer_fee`, `negative_balance`, `buyer_protection`,
    //     `custody`. Which provider mechanism moves the merchant's share, and what the platform keeps.
    //   - whose supply it is — `seller_of_record`, `regime`, `charge_type_by_posture`, `tax_status_hold`.
    //     These decide who the buyer contracts with, who owes the VAT, and which documents exist at all.
    //     They are not presentation: a pairing the posture table forbids is refused before a payment is
    //     assembled, because a settled sale cannot be re-classified afterwards — moving it does not adjust
    //     a number, it makes every document already issued describe a transaction that did not happen.
    //   - the paperwork — `numbering`, `self_billing`, `receipts`, `fallback`, `vouchers`, `seller_record`,
    //     `seller_activity`, `seller_data_escalation`.
    //
    // Choosing the charge type is a liability decision, not a technical one: it moves the merchant of
    // record between the platform and the connected account, and with it who the buyer's receipt names,
    // who bears a dispute, and who pays the provider's processing fee. Which posture a platform should
    // declare is a jurisdiction question — the decision matrix lives in the documentation, not here.
    //
    // Full prose: https://docs.pushery.com/billing-for-laravel/marketplace/overview
    // Driver authors: https://docs.pushery.com/billing-for-laravel/guides/upgrading
    'marketplace' => [
        'enabled' => EnvSwitch::read(env('BILLING_MARKETPLACE_ENABLED'), false, 'BILLING_MARKETPLACE_ENABLED'),

        /*
        | Buyer protection: the payout waits until the buyer says they got what
        | they bought, or until enough time passes that their silence counts as
        | consent. The money is never held by this application — it stays with
        | the payment provider and a release is an instruction to it. Holding
        | other people's money is a regulated activity, and doing it by accident
        | is doing it without a license.
        |
        | "account_type" must be one that lets a payout be held back at all;
        | accounts that pay out on the provider's own schedule are refused
        | rather than run as protection that only appears to work.
        |
        | "decide_after_days" is the deadline nothing can stop, and it has to
        | finish inside "provider_limit_days" with "margin_days" to spare: past
        | that wall the money goes out whatever this says.
        */
        // Which money flow this installation uses with its provider. It is a money-flow decision made with
        // the provider, not a per-sale one — and it has to agree with the seller-of-record posture, which is
        // checked before a routed payment is assembled rather than after one has been sent.
        // Defaults to separate transfers because the shipped posture whitelist holds only
        // `platform_deemed_supplier`, and `charge_type_by_posture` below does not permit that posture on a
        // destination charge: a `destination` default would be the one pairing the table forbids.
        //
        // Heads up — which entry point you use matters on this shape, and one of the two refuses on purpose.
        //
        // Separate transfer takes the whole payment and then makes a second provider call to move the
        // merchant their share. That call ships: `StripeMerchantTransfers::transferShare()`, bound
        // unconditionally, made by `RoutedPayment::charge()` for a payment that succeeds at once, and by the
        // `payment_intent.succeeded` confirmation for one that clears later. A hosted one-off purchase and a
        // hosted tip take this lane too: the session carries no routing, the row is written pending when it
        // opens, and the confirmation moves the share. So does a hosted subscription: the merchant's account
        // and the fee terms ride in the subscription's metadata, and each paid cycle writes its row and moves
        // the share.
        //
        // `PaymentRails::charge()` refuses it, and that refusal is permanent rather than a placeholder: the
        // transfer can only go out after the payment has succeeded, which is after that method has already
        // returned. A rail that accepted the routing would take the buyer's money and have no moment left in
        // which to pay the merchant.
        'charge_type' => env('BILLING_MARKETPLACE_CHARGE_TYPE', 'separate_transfer'),

        'buyer_protection' => [
            /*
            | Whether the merchant's share waits instead of moving the moment the payment succeeds.
            |
            | Off by default, and the default is the whole safety of this switch: with it off the payment
            | path is byte-identical to what it always was, so no existing installation changes behavior on
            | an upgrade. Turning it on is a decision about when a seller is paid, which is not one a package
            | may make on an operator's behalf.
            |
            | It applies to the `separate_transfer` lane only — the one where this package moves the share
            | itself. On a destination charge the provider moves the money as the payment settles, and there
            | is no moment in between for anything here to hold.
            */
            'enabled' => EnvSwitch::read(env('BILLING_BUYER_PROTECTION'), false, 'BILLING_BUYER_PROTECTION'),
            'account_type' => env('BILLING_BUYER_PROTECTION_ACCOUNT_TYPE', 'express'),
            'confirm_after_days' => is_numeric($confirmAfterDays = env('BILLING_BUYER_PROTECTION_CONFIRM_AFTER_DAYS')) && (int) $confirmAfterDays >= 1 ? (int) $confirmAfterDays : 14,
            'decide_after_days' => is_numeric($decideAfterDays = env('BILLING_BUYER_PROTECTION_DECIDE_AFTER_DAYS')) && (int) $decideAfterDays >= 1 ? (int) $decideAfterDays : 60,
            'provider_limit_days' => is_numeric($providerLimitDays = env('BILLING_BUYER_PROTECTION_PROVIDER_LIMIT_DAYS')) ? (int) $providerLimitDays : 90,
            'margin_days' => is_numeric($marginDays = env('BILLING_BUYER_PROTECTION_MARGIN_DAYS')) && (int) $marginDays >= 1 ? (int) $marginDays : 20,
        ],

        /*
        | A merchant's subscription paid from the balance a host keeps for its
        | users (`InternalBalance`), renewed by `billing:run` through
        | `BalanceSubscriptions`.
        |
        | "shortfall" is what happens when the balance does not cover a renewal.
        | "retry" puts the subscription into arrears as a refused card does: the
        | cure window starts, the buyer is reminded, the period is asked for once
        | a day, and the subscription ends when the window has run out. "end"
        | ends it with the last period it paid for.
        */
        'internal_balance' => [
            'subscriptions' => [
                'shortfall' => 'retry',
            ],
        ],

        /*
        | A merchant who owes the platform money — a clawback that could not take
        | it back from the provider. Offsetting the debt against their next
        | settlement is the default; switching it off is a commercial choice, not
        | a technical one, and the debt then remains a claim to pursue rather
        | than disappearing.
        |
        | "claim_after_days" is how long a debt may sit untouched before it counts
        | as a receivable to chase. How long a platform waits is its own terms —
        | baked into code it would silently apply somebody else's.
        */
        'negative_balance' => [
            'offset_against_payouts' => EnvSwitch::read(env('BILLING_MARKETPLACE_OFFSET_DEBT'), true, 'BILLING_MARKETPLACE_OFFSET_DEBT'),
            'claim_after_days' => is_numeric($claimAfterDays = env('BILLING_MARKETPLACE_CLAIM_AFTER_DAYS')) && (int) $claimAfterDays >= 1 ? (int) $claimAfterDays : 90,
        ],

        /*
        | The dispute rate at which a seller needs a look, as a share of payments:
        | 0.01 is one dispute per hundred payments. A rate read through
        | DisputeRates is compared with it by reachesWarningThreshold().
        |
        | The card networks judge a seller by the month. Mastercard monitors a
        | seller above 1% with at least 100 chargebacks, and calls it excessive
        | from 1.5% with at least 100 in each of two consecutive months. Visa
        | counts disputes and fraud reports together and calls a seller
        | excessive from 1.5% in the US, Canada, the EU and Asia-Pacific (since
        | 1 April 2026), with at least 1,500 cases in the month.
        |
        | The default warns at Mastercard's monitoring line. It sits below both
        | excessive lines on purpose: the package counts disputes and no fraud
        | reports, so the rate it reads is lower than the one Visa measures.
        */
        'dispute_rate' => [
            'warn_at' => is_numeric($marketplaceDisputeRateWarnAt = env('BILLING_MARKETPLACE_DISPUTE_RATE_WARN_AT')) && (float) $marketplaceDisputeRateWarnAt >= 0 ? (float) $marketplaceDisputeRateWarnAt : 0.01,
        ],

        'seller_of_record' => [
            // platform_deemed_supplier | seller_of_record | platform_intermediary
            'default_posture' => env('BILLING_MARKETPLACE_POSTURE', 'platform_deemed_supplier'),

            // The postures you have deliberately opted into. Resolving one outside this list is refused.
            'allowed_postures' => ['platform_deemed_supplier'],

            // Default classification of what is sold. true = electronically-supplied service (Art. 9a
            // applies); false = physical goods. Override per product class through the resolver.
            'supplies_are_electronic' => EnvSwitch::read(env('BILLING_MARKETPLACE_SUPPLIES_ELECTRONIC'), true, 'BILLING_MARKETPLACE_SUPPLIES_ELECTRONIC'),

            // The Art. 9a rebuttal: `seller_of_record` for an electronic supply is refused unless all four are
            // true. A platform that sets its own terms, authorizes billing or approves the supply cannot
            // truthfully assert these — leave them false and stay the deemed supplier.
            'art9a_rebuttal_asserted' => EnvSwitch::read(env('BILLING_MARKETPLACE_ART9A_REBUTTAL'), false, 'BILLING_MARKETPLACE_ART9A_REBUTTAL'),
            'no_agb_control' => false,
            'no_billing_authorization' => false,
            'no_supply_authorization' => false,
        ],

        // Goods whose sale makes the platform their supplier (Art. 14a VAT Directive, § 3 Abs. 3a UStG): an
        // imported consignment worth up to 150 euros, whoever sells it, and goods in the Union sold by a seller
        // established outside it to somebody who is not a business. A routed sale of goods is classified from the
        // consignment its lane passes. Under a tax profile that documents such a sale it goes ahead as the
        // platform's own supply, with both documents and both returns; under any other it is refused before any
        // money moves.
        //
        // `ioss_number` is the number the platform is registered under in the import scheme, IM followed by ten
        // digits, and an imported consignment is refused without it. `union_scheme` is your statement that the
        // platform declares its supplies of goods already in the Union in the Union scheme: the receipt this package
        // issues for such a supply is enough only there, so those sales are refused until it is true.
        'deemed_supply_of_goods' => [
            'ioss_number' => env('BILLING_MARKETPLACE_IOSS_NUMBER'),
            'union_scheme' => EnvSwitch::read(env('BILLING_MARKETPLACE_DEEMED_SUPPLY_UNION_SCHEME'), false, 'BILLING_MARKETPLACE_DEEMED_SUPPLY_UNION_SCHEME'),
        ],

        // What a platform asks a seller for at onboarding.
        //
        // The fields a reporting duty adds are collected from every seller by default, not only from the
        // ones the duty currently covers. A seller's classification changes the day they take on different
        // work, and a platform that only asked the sellers it already knew about then has to chase the
        // rest — after the year has closed, under a deadline, from people who have gone quiet. That chase
        // ends in withholding money from sellers who did nothing wrong.
        //
        // Switch it off and those fields are asked for only once a duty actually applies. That is a real
        // choice with a real cost on both sides: asking somebody for an identifier no law demands is an
        // imposition, and not asking means the later chase. The fields needed to settle at all — where to
        // send the document, where to send the money — are never affected either way.
        /*
        | Where a produced seller-reporting record is copied to, beside the row that
        | keeps its exact bytes.
        |
        | Null is a supported answer rather than a missing setting: an operator whose
        | accounting collects the file from the record itself needs no second copy, and
        | writing one anyway would put a document containing sellers' figures somewhere
        | nobody asked for it. The record is kept either way — the copy is a convenience,
        | never the evidence.
        */
        'reporting' => [
            'export_disk' => env('BILLING_REPORTING_EXPORT_DISK'),
            'export_path' => env('BILLING_REPORTING_EXPORT_PATH', 'reporting'),
        ],

        // The route of the screen where a creator declares or renews their tax standing, if your application
        // has one. The package has no such screen: the standing is recorded by your own flow. Named here, a
        // reminder that an attestation is due carries a button to it; left empty, the reminder says the
        // same without one.
        'tax_standing_route' => env('BILLING_MARKETPLACE_TAX_STANDING_ROUTE'),

        // The route of the screen where a seller completes their record, if your application has one. The
        // record lives in your application, so the screen does too. Named here, a reminder about missing
        // seller details carries a button to it; left empty, the reminder says the same without one.
        'seller_record_route' => env('BILLING_MARKETPLACE_SELLER_RECORD_ROUTE'),

        'seller_record' => [
            'collect_precautionary' => EnvSwitch::read(env('BILLING_MARKETPLACE_COLLECT_PRECAUTIONARY'), true, 'BILLING_MARKETPLACE_COLLECT_PRECAUTIONARY'),
        ],

        // When a seller is active enough to be asked to declare their standing.
        //
        // These numbers drive one rule: when to ask a seller to declare their standing. It fires as soon as
        // either measure is reached — a platform setting, meant to be early, since asking a question sooner
        // than strictly necessary costs nothing. Move them freely; they are yours.
        //
        // They do not set the reporting duty's de-minimis exemption, and the similarity is a trap worth
        // naming here because the two read almost identically. That boundary is set by law, holds only
        // while both measures stay under, and lives under `billing.reporting.goods_de_minimis.*` — a
        // separate family, deliberately. With the shipped defaults the two agree at the money figure: a
        // seller paid exactly that much is asked to declare and is reportable as well. That is where the
        // German statute draws its line, not a reason to merge the two.
        //
        // They must not be coupled: a second copy of the exemption reading these keys would move the
        // statutory boundary with the declaration trigger, in the over-reporting direction. Reporting data
        // that need not be reported is itself an incorrect report and a data protection breach at the same
        // time, so that direction is not the cautious one.
        //
        // The test is activity, never intent. Somebody who sells regularly is trading whether or not they
        // make anything on it.
        'seller_activity' => [
            'sales_threshold' => is_numeric($marketplaceSalesThreshold = env('BILLING_MARKETPLACE_SALES_THRESHOLD')) && (int) $marketplaceSalesThreshold >= 0 ? (int) $marketplaceSalesThreshold : 30,
            'proceeds_threshold_minor' => is_numeric($marketplaceProceedsThresholdMinor = env('BILLING_MARKETPLACE_PROCEEDS_THRESHOLD_MINOR')) && (int) $marketplaceProceedsThresholdMinor >= 0 ? (int) $marketplaceProceedsThresholdMinor : 200000,
            // How each figure is compared with its threshold: `>=` (reaching it is enough) or `>`.
            'sales_comparison' => env('BILLING_MARKETPLACE_SALES_COMPARISON', '>='),
            'proceeds_comparison' => env('BILLING_MARKETPLACE_PROCEEDS_COMPARISON', '>='),
            // What the figures are counted over: `calendar_year`, or `rolling_year` for the 365 days up to now.
            'window' => env('BILLING_MARKETPLACE_ACTIVITY_WINDOW', 'calendar_year'),
        ],

        // What happens when a seller does not supply the data a reporting duty needs.
        //
        // Reminders go to everyone with an incomplete record — asking is free and the data is wanted. The
        // measure only follows where the missing data is legally required of that seller: suspending an
        // account or holding somebody's earnings over data nobody is entitled to demand is not compliance,
        // it is withholding a service on the strength of a rule that does not apply to them. Extending it
        // anyway is a contract question between a platform and its sellers, so it is off by default.
        //
        // A withholding is capped by the money rail's own deadline. "Held until they cooperate" is
        // open-ended and the rail is not; a hold that outran it would not be stricter, it would be a
        // payment nobody can complete.
        'seller_data_escalation' => [
            'first_reminder_after_days' => is_numeric($firstReminderAfterDays = env('BILLING_MARKETPLACE_FIRST_REMINDER_DAYS')) && (int) $firstReminderAfterDays >= 1 ? (int) $firstReminderAfterDays : 7,
            'second_reminder_after_days' => is_numeric($secondReminderAfterDays = env('BILLING_MARKETPLACE_SECOND_REMINDER_DAYS')) && (int) $secondReminderAfterDays >= 1 ? (int) $secondReminderAfterDays : 30,
            'measure_after_days' => is_numeric($measureAfterDays = env('BILLING_MARKETPLACE_MEASURE_AFTER_DAYS')) && (int) $measureAfterDays >= 1 ? (int) $measureAfterDays : 60,
            // suspend_sales | withhold_payout — two very different impositions, and neither is obviously
            // the gentler one: stopping somebody selling ends their income, holding their money leaves them
            // selling and unpaid.
            'measure' => env('BILLING_MARKETPLACE_DATA_MEASURE', 'withhold_payout'),
            'measure_precautionary_gaps' => EnvSwitch::read(env('BILLING_MARKETPLACE_MEASURE_PRECAUTIONARY'), false, 'BILLING_MARKETPLACE_MEASURE_PRECAUTIONARY'),
            'withhold_up_to_days' => is_numeric($withholdUpToDays = env('BILLING_MARKETPLACE_WITHHOLD_UP_TO_DAYS')) && (int) $withholdUpToDays >= 1 ? (int) $withholdUpToDays : 90,
            // The rail's own limit. Read here, defined by the payout schedule — this never sets it.
            'payout_deadline_days' => is_numeric($payoutDeadlineDays = env('BILLING_MARKETPLACE_PAYOUT_DEADLINE_DAYS')) && (int) $payoutDeadlineDays >= 1 ? (int) $payoutDeadlineDays : 90,
            // What follows when a withholding has run as long as it may without the data arriving. The money
            // moves either way, because the rail's limit is not negotiable; the question is whether the seller
            // stays held to the duty. suspend_sales converts the withholding into a suspension, release ends
            // it with the money. A decision for you and your advisers, so it is set here rather than guessed.
            'on_withholding_exhausted' => env('BILLING_MARKETPLACE_ON_WITHHOLDING_EXHAUSTED', 'suspend_sales'),
        ],

        // What happens while a merchant's tax standing is unestablished. Both locks default on, and both
        // are inert under a jurisdiction profile that requires the hold — turning payouts back on there
        // would amount to choosing a default standing for people whose standing nobody knows.
        //
        // There is deliberately no key naming a default standing. Both possible defaults are wrong in
        // opposite directions: one states tax that is not owed and lands the liability on the recipient,
        // the other understates a real one. A consumer who wants no hold changes the profile, rather than
        // inventing an answer to a question that was not asked.
        // When nobody knows how a merchant's supply is taxed, neither selling on their behalf nor paying
        // them out is safe — there is no conservative guess, because assuming they charge tax normally and
        // assuming they do not produce errors that point in opposite directions.
        //
        // `enforce_from` is the date the hold starts biting, and it is null until you set one. That is not
        // the switches below being ignored: they say what is held, this says from when, and with no date
        // the answer is "not yet". The separation exists because of what happens on the day it starts. A
        // merchant with no recorded standing is `Unclarified`, which is exactly the state that blocks — so
        // on an established marketplace, switching this on with today's date stops every creator who has
        // not yet declared, all at once, for something they were never asked for.
        //
        // So pick a date far enough out to collect declarations, tell the merchants who are missing one,
        // and let the date arrive. `billing:marketplace:preflight` reports an unset date as outstanding
        // rather than as configured, because a hold that never begins is one nobody can rely on.
        //
        // A jurisdiction profile that requires the hold overrides all three of these: there the hold is a
        // legal condition rather than a rollout, and a date cannot postpone it.
        'tax_status_hold' => [
            'blocks_payouts' => EnvSwitch::read(env('BILLING_MARKETPLACE_HOLD_BLOCKS_PAYOUTS'), true, 'BILLING_MARKETPLACE_HOLD_BLOCKS_PAYOUTS'),
            'blocks_sales' => EnvSwitch::read(env('BILLING_MARKETPLACE_HOLD_BLOCKS_SALES'), true, 'BILLING_MARKETPLACE_HOLD_BLOCKS_SALES'),
            'enforce_from' => env('BILLING_MARKETPLACE_HOLD_ENFORCE_FROM'),

            // How many days before that date the merchants who have not declared are told it is coming.
            //
            // The instruction above says to tell them; this is the part that says when. Too early is
            // forgotten by the time it matters, and too late is not a warning — a merchant needs longer to
            // produce a declaration than a checkout takes to fail.
            //
            // Nobody is warned while `enforce_from` is unset: with no date there is no deadline to warn
            // about, and inventing one to have something to say is worse than silence.
            'warn_days_before' => is_numeric($holdWarnDaysBefore = env('BILLING_MARKETPLACE_HOLD_WARN_DAYS_BEFORE')) && (int) $holdWarnDaysBefore >= 1 ? (int) $holdWarnDaysBefore : 30,
        ],

        // Which shape a routed sale has: the platform reselling in its own name (`commission_chain`), or
        // the platform arranging somebody else's sale (`intermediation`). The two produce different
        // documents, different turnover, and different parties on a receipt — so a sale is classified once,
        // at the sale, and the answer is frozen onto the document it produces.
        //
        // The allow-list works like `allowed_postures` above and for the same reason: falling into a regime
        // is never acceptable. A platform that has not said it arranges other people's sales must not begin
        // to because a product was classified in a way nobody looked at.
        'regime' => [
            'default' => env('BILLING_MARKETPLACE_REGIME', 'commission_chain'),
            'allowed' => ['commission_chain'],
        ],

        // The visible prefix for each document series the platform numbers itself.
        //
        // The keys are the document roles (see the DocumentSeries enum); the values are a jurisdiction's
        // letters. These are the German defaults — buyer receipt F, self-billed invoice G, private
        // settlement note A, commission invoice P, and a K-prefixed correction series paired to each. A
        // consumer elsewhere maps the same roles to their own letters. A role with no configured prefix is
        // refused at allocation rather than numbered with a blank, so a missing entry cannot mint a
        // malformed number that then has to be corrected — which is itself a numbered event.
        //
        // The number format is PREFIX-YYYY-####### (a seven-digit running number that restarts each year
        // per series). Gaps are harmless; a duplicate or a renumbering is not, and neither can happen: the
        // sequence only ever advances, and a written number is frozen.
        'numbering' => [
            'series' => [
                'buyer_receipt' => 'F',
                'self_billed_invoice' => 'G',
                'settlement_note' => 'A',
                'commission_invoice' => 'P',
                'buyer_receipt_correction' => 'KF',
                'self_billed_invoice_correction' => 'KG',
                'settlement_note_correction' => 'KA',
                'commission_invoice_correction' => 'KP',
            ],
        ],

        // Whether a self-billed document requires a prior agreement with the creator.
        //
        // On by default, and it opts out only explicitly. A self-billed document is an invoice only if both
        // sides agreed to the arrangement before it; a document issued without that agreement is not an
        // invoice and cannot be repaired. A jurisdiction that does not demand the agreement turns this off —
        // but never implicitly: a missing or non-boolean value keeps the requirement, because the fail-safe
        // is to require it. The clause text and the onboarding screen belong to the consumer; the package
        // ships only the record and the guard.
        'self_billing' => [
            // Whether the platform settles creators by self-billing at all. On by default: a marketplace in a
            // jurisdiction where self-billing is the norm issues the documents itself. A consumer that does
            // not self-bill turns this off and stays in the fallback lane — the creator submits their own
            // invoice — and never calls the engine. It is a backstop, not the routing decision: the caller
            // checks this before settling, and the engine refuses loudly if it is reached while off, rather
            // than issue a document a disabled platform never meant to.
            'enabled' => EnvSwitch::read(env('BILLING_MARKETPLACE_SELF_BILLING_ENABLED'), true, 'BILLING_MARKETPLACE_SELF_BILLING_ENABLED'),

            'require_agreement' => EnvSwitch::read(env('BILLING_MARKETPLACE_SELF_BILLING_AGREEMENT'), true, 'BILLING_MARKETPLACE_SELF_BILLING_AGREEMENT'),
        ],

        // What the buyer's receipt collects, and when.
        //
        // A consumer sale carries no invoicing duty, so the receipt is chosen from the purchase and
        // collects the least data: a small domestic purchase gets a simplified receipt, a larger or
        // cross-border one a plain payment record, and only a buyer who asks for a full invoice has their
        // name and address collected. The threshold below is the gross, in minor units, up to and including
        // which a domestic purchase gets the simplified receipt — the German § 33 UStDV figure, €250.00, so
        // it is profile knowledge, not a universal.
        'receipts' => [
            'small_amount_threshold_minor' => is_numeric($marketplaceReceiptSmallAmountMinor = env('BILLING_MARKETPLACE_RECEIPT_SMALL_AMOUNT_MINOR')) && (int) $marketplaceReceiptSmallAmountMinor >= 0 ? (int) $marketplaceReceiptSmallAmountMinor : 25_000,
        ],

        // The fallback lane — where a creator the platform does not self-bill submits their own invoice.
        'fallback' => [
            // How far, in minor units, a submitted invoice's net or tax may deviate from what the creator
            // earned that period before it is a review finding. The default is exact (0): the platform pays
            // out what the creator earned, not what they wrote, and a mismatch holds the payout.
            'tolerance_minor' => is_numeric($marketplaceFallbackToleranceMinor = env('BILLING_MARKETPLACE_FALLBACK_TOLERANCE_MINOR')) && (int) $marketplaceFallbackToleranceMinor >= 0 ? (int) $marketplaceFallbackToleranceMinor : 0,
        ],

        // Which quantity stays fixed when the same thing is sold into markets with different tax rates.
        //
        // Something has to move: the buyer's price, the creator's payout and the tax cannot all stay put
        // when the rate changes. `uniform_gross` keeps one price everywhere and lets the payout absorb the
        // difference — the default, because a price that varies by country is visible to buyers and hard to
        // explain, and the creator sees the variation per position on their statement rather than as an
        // unexplained total. `uniform_payout` keeps the payout predictable and moves the buyer's price.
        //
        // A creator names their target payout rather than the buyer's price. That direction is what makes a
        // change in their own tax standing visible: naming a fan price leaves it fixed while the payout
        // moves underneath them.
        'pricing' => [
            'mode' => env('BILLING_MARKETPLACE_PRICING_MODE', 'uniform_gross'),
        ],

        // Which money routing is compatible with which declared seller.
        //
        // Two independent axes: the charge type decides who the provider treats as the merchant of record,
        // the posture decides who the documents name as the seller. Neither determines the other — for
        // electronic services the seller is assigned by law regardless of how the money flows — and because
        // they are independent they can diverge. A pair that disagrees is not an error anybody sees; it is
        // a receipt and a settlement describing different transactions, found in an audit.
        //
        // The default reads: a destination charge makes the connected account the merchant of record, so it
        // fits a posture where the merchant is the seller. A platform that is the deemed supplier must take
        // the whole payment itself and move the merchant's share separately, whatever it would prefer.
        //
        // This is a table, not wiring: a consumer whose legal reading differs changes values here.
        'charge_type_by_posture' => [
            'destination' => ['seller_of_record', 'platform_intermediary'],
            'separate_transfer' => ['platform_deemed_supplier', 'platform_intermediary'],
        ],

        // Tips and pay-what-you-want: a fan-chosen amount run through the ordinary sale pipeline, not a
        // donation side path. Off by default. A tip takes the ordinary commission unless a tip rate is set;
        // a PWYW price is floored on the server, because a buyer-chosen price is the one place the
        // anti-injection stance would otherwise lapse.
        'tips' => [
            'enabled' => EnvSwitch::read(env('BILLING_MARKETPLACE_TIPS'), false, 'BILLING_MARKETPLACE_TIPS'),
            'commission_bps' => is_numeric($marketplaceTipsCommissionBps = env('BILLING_MARKETPLACE_TIPS_COMMISSION_BPS')) && (int) $marketplaceTipsCommissionBps >= 0 ? (int) $marketplaceTipsCommissionBps : null,

            // What the tip line is called on the buyer's hosted checkout page — the one string this
            // package puts in front of a buyer on somebody else's site. Configurable because a package
            // that hardcoded it in English would put a foreign word on a German checkout, and the default
            // deliberately names the act rather than the merchant: whose page it is and whose name belongs
            // on it is the consumer's to decide, and a provider page is not where this package starts
            // composing sentences about other people.
            'line_name' => env('BILLING_MARKETPLACE_TIPS_LINE_NAME', 'Tip'),

            // The floor a buyer-chosen tip must clear, enforced on the server like the sale floor below.
            // Null inherits that one, which is the honest default: an operator who has said a buyer-chosen
            // amount below X is not worth a transaction has said something the provider's fee makes true of
            // both entries. Set it to allow a voluntary payment lower than a purchase -- or to 0 to carry no
            // floor on tips at all, which is a different answer from saying nothing.
            'minimum_minor' => is_numeric($marketplaceTipsMinimumMinor = env('BILLING_MARKETPLACE_TIPS_MINIMUM_MINOR')) && (int) $marketplaceTipsMinimumMinor >= 0 ? (int) $marketplaceTipsMinimumMinor : null,
        ],
        'pwyw' => [
            'minimum_minor' => is_numeric($marketplacePwywMinimumMinor = env('BILLING_MARKETPLACE_PWYW_MINIMUM_MINOR')) && (int) $marketplacePwywMinimumMinor >= 0 ? (int) $marketplacePwywMinimumMinor : 0,
        ],

        // The fee the buyer pays on a C2C sale — a separate supply from the seller-side commission, and
        // the platform's own first supply in the intermediary posture. Off by default. Its place of supply
        // is where the mediated sale happens, not where the buyer banks, and it is quoted gross. Kept on
        // its own revenue account because netting it into the item price or the seller's turnover would
        // make a taxable supply of the platform's own disappear — the account number is config, the
        // separateness is structure.
        'buyer_fee' => [
            'enabled' => EnvSwitch::read(env('BILLING_MARKETPLACE_BUYER_FEE'), false, 'BILLING_MARKETPLACE_BUYER_FEE'),
            'model' => env('BILLING_MARKETPLACE_BUYER_FEE_MODEL', 'percent'),
            'bps' => is_numeric($marketplaceBuyerFeeBps = env('BILLING_MARKETPLACE_BUYER_FEE_BPS')) && (int) $marketplaceBuyerFeeBps >= 0 ? (int) $marketplaceBuyerFeeBps : 0,
            'fixed_minor' => is_numeric($marketplaceBuyerFeeFixedMinor = env('BILLING_MARKETPLACE_BUYER_FEE_FIXED_MINOR')) && (int) $marketplaceBuyerFeeFixedMinor >= 0 ? (int) $marketplaceBuyerFeeFixedMinor : 0,
            'revenue_account' => env('BILLING_MARKETPLACE_BUYER_FEE_ACCOUNT', '8510'),

            // Where the mediated sale happens — the fee's place of supply, and not where the buyer banks.
            // A mediation is supplied where the transaction it mediates is, so the buyer's own seat never
            // moves this. Left unset, the shipped checkout states the sale's currency region, which is what
            // that lane actually knows about the transaction; an installation that can answer more precisely
            // sets it, or supplies its own checkout.
            'place_of_supply' => env('BILLING_MARKETPLACE_BUYER_FEE_PLACE'),
        ],

        // The seller's commission — the platform's second intermediation supply, and the mirror of the
        // buyer fee above. Under intermediation the platform arranges somebody else's sale and charges the
        // seller for arranging it; that fee is a taxable supply of the platform's own, and the seller needs
        // a document for it to deduct the tax on what was kept from them.
        //
        // Off by default, so no existing installation changes: with this switched off a mediated sale still
        // produces exactly the one document it produces today.
        //
        // Two differences from the buyer fee, both deliberate. A fixed commission is capped by the sale — it
        // comes out of the payout, and a fee larger than the sale would owe the seller a negative amount.
        // And the calculator refuses outside intermediation rather than returning nothing: a commission in
        // the commission chain is the named red line, and refusing before a number is drawn keeps a gapless
        // series from spending one on a document that must not exist.
        'seller_fee' => [
            'enabled' => EnvSwitch::read(env('BILLING_MARKETPLACE_SELLER_FEE'), false, 'BILLING_MARKETPLACE_SELLER_FEE'),
            'model' => env('BILLING_MARKETPLACE_SELLER_FEE_MODEL', 'percent'),
            'bps' => is_numeric($marketplaceSellerFeeBps = env('BILLING_MARKETPLACE_SELLER_FEE_BPS')) && (int) $marketplaceSellerFeeBps >= 0 ? (int) $marketplaceSellerFeeBps : 0,
            'fixed_minor' => is_numeric($marketplaceSellerFeeFixedMinor = env('BILLING_MARKETPLACE_SELLER_FEE_FIXED_MINOR')) && (int) $marketplaceSellerFeeFixedMinor >= 0 ? (int) $marketplaceSellerFeeFixedMinor : 0,

            // Its own account, because it is its own supply. Booking both intermediation fees to one account
            // would make the two indistinguishable in an export that has to tell them apart.
            'revenue_account' => env('BILLING_MARKETPLACE_SELLER_FEE_ACCOUNT', '8511'),
        ],

        'fee' => [
            // Which side of an uneven percentage split keeps the leftover minor unit. A commercial
            // per-transaction rounding leaves one cent to assign, and at volume that assignment is real
            // money, so it is a documented contract choice, not an accident of code:
            //
            //   platform_first — the residual cent goes to the fee (the platform). This is the default,
            //                    matching the per-transaction commercial rounding decided for the ledger.
            //   creator_first  — the residual cent goes to the net (the creator). This is the only order
            //                    that hits an exact target payout, at the cost of the platform's cent; a
            //                    consumer using it must show the resulting payout, never treat the input as
            //                    a promise.
            'rounding' => env('BILLING_MARKETPLACE_FEE_ROUNDING', 'platform_first'),

            // What happens to the platform's own commission when a sale is unwound:
            //
            //   refund — the platform gives it back in proportion to what was refunded. The default,
            //            because it is the only value under which a refund nets to zero across the three
            //            parties: buyer made whole, merchant returns their share, platform returns its cut.
            //   retain — the platform keeps it, on the ground that it performed the handling and a refund
            //            does not undo that. Legitimate, but the merchant is then short by the retained
            //            amount, so a consumer choosing it must be able to show them why.
            //
            // Not available under the commission_chain regime, and refused at preflight rather than at the
            // first refund. Retaining a fee presupposes a document the platform issued the merchant for a
            // service; a commission chain has none — the platform buys and resells, and unwinding the sale
            // unwinds both supplies. Money kept afterwards sits on no supply at all, which is turnover on a
            // tax return with nothing behind it.
            'refund_policy' => env('BILLING_MARKETPLACE_FEE_REFUND_POLICY', 'refund'),

            // What the platform keeps, as basis points and a flat amount. Both, because both are ordinary:
            // the provider's own pricing is a percentage plus a fixed amount per transaction, and a
            // marketplace that could express only one of them would have to approximate the other.
            //
            // Both default to zero, and that is the neutral position rather than a placeholder. A package
            // that shipped a take rate would be choosing a consumer's commercial terms for them, and a rate
            // nobody set is far more likely to be an oversight than an intention.
            //
            // The rate is a net rate: it is applied to the transaction's net, not to what the buyer paid.
            //
            // It is also a gross take: what the platform keeps before the provider's own processing fee.
            // Under the shipped account type (`marketplace.onboarding.account_type` = `express`) that fee
            // comes out of the platform's balance — measured, see that setting — so the margin is this
            // figure minus the provider's percentage and per-transaction amount. The package does not
            // subtract it, and could not: it does not know your pricing with the provider, and inventing a
            // deduction would make every payout figure wrong by a guess. On a small sale the difference is
            // the whole margin.
            //
            // Two places cannot state it when the payment is made, and saying so here is the point. Stripe's
            // hosted subscription on the destination lane takes a percentage of the invoice total, which
            // includes the buyer's tax: each renewal's draft invoice is set to the fee on the net before
            // Stripe charges it, and the first cycle, paid as the checkout completes, withholds the gross
            // percentage. The hosted one-off purchase needs an absolute fee at the moment the session opens,
            // before the buyer's rate is a fact, so at a tax-inclusive price it withholds the fee on the price.
            // Both have the commission on the tax given back as part of the fee after the payment. Every
            // ledger row says which base its commission was taken on, in `commission_tax_bps`. A promise with
            // an undisclosed exception is how the two bases diverged in the first place.
            'default_bps' => is_numeric($marketplaceFeeBps = env('BILLING_MARKETPLACE_FEE_BPS')) && (int) $marketplaceFeeBps >= 0 ? (int) $marketplaceFeeBps : 0,
            'default_flat_minor' => is_numeric($marketplaceFeeFlatMinor = env('BILLING_MARKETPLACE_FEE_FLAT_MINOR')) && (int) $marketplaceFeeFlatMinor >= 0 ? (int) $marketplaceFeeFlatMinor : 0,

            // Who economically bears the payment provider's own processing fee. This is separate from the
            // platform's commission and changes the net arithmetic: under a destination charge the provider
            // deducts it from the connected account unless the application fee covers it.
            //
            // The default follows the market: the merchant bears it, as they would selling anywhere else.
            // The package only records which side carries it — it never invoices the provider's fee, which
            // the provider bills the platform directly.
        ],

        // Who holds the money on a routed sale. The safe default is that the payment provider holds it end
        // to end (the platform never has other people's funds on its own account); the package ships only
        // this path. Holding funds on a platform-owned account is a regulated activity in most
        // jurisdictions, so `platform_held` is refused at boot unless the host binds a
        // PaymentServiceLicenseAttestation — the package will not let an unaware consumer become an
        // unlicensed money holder by flipping a flag. There is deliberately no yield/interest option: paying
        // interest on held funds is a further regulated activity the package does not offer.
        /*
        | Vouchers. OFF by default, and deliberately so: a balance customers pay
        | into is a supervised question the moment it can be recharged, cashed
        | out or handed on. This one can do none of those — there is no method
        | for any of them — but it is still
        | something to switch on knowingly rather than to find running.
        |
        | "instrument_type" decides when the tax falls, and it is frozen on each
        | voucher at issue: a supply already made cannot be re-decided by a later
        | change here. Where you sell into many countries at many rates, neither
        | the place nor the rate is fixed when a voucher is sold, so nothing is
        | taxed yet — that is "multi_purpose". With exactly one country and one
        | rate the supply is determined at issue, and "single_purpose" is right.
        |
        | The reporting threshold is a supervisory figure, not a package one: the
        | counter produces a defensible number and raises the alarm; filing
        | anything is a decision a person makes.
        */
        'vouchers' => [
            'enabled' => EnvSwitch::read(env('BILLING_VOUCHERS_ENABLED'), false, 'BILLING_VOUCHERS_ENABLED'),
            'instrument_type' => env('BILLING_VOUCHER_INSTRUMENT_TYPE', 'multi_purpose'),
            'expire_after_days' => is_numeric($voucherExpireAfterDays = env('BILLING_VOUCHER_EXPIRE_AFTER_DAYS')) && (int) $voucherExpireAfterDays >= 1 ? (int) $voucherExpireAfterDays : 1095,
            'volume_window_months' => is_numeric($voucherVolumeWindowMonths = env('BILLING_VOUCHER_VOLUME_WINDOW_MONTHS')) && (int) $voucherVolumeWindowMonths >= 1 ? (int) $voucherVolumeWindowMonths : 12,
            'volume_threshold_minor' => is_numeric($voucherVolumeThresholdMinor = env('BILLING_VOUCHER_VOLUME_THRESHOLD_MINOR')) && (int) $voucherVolumeThresholdMinor >= 0 ? (int) $voucherVolumeThresholdMinor : 100_000_000,
            'volume_warn_at_percent' => is_numeric($voucherVolumeWarnAtPercent = env('BILLING_VOUCHER_VOLUME_WARN_AT_PERCENT')) && (int) $voucherVolumeWarnAtPercent >= 0 ? (int) $voucherVolumeWarnAtPercent : 80,
        ],

        'custody' => [
            'platform_held' => EnvSwitch::read(env('BILLING_MARKETPLACE_PLATFORM_HELD'), false, 'BILLING_MARKETPLACE_PLATFORM_HELD'),
        ],

        // Provider events about a merchant arrive on their own endpoint, signed with their own key. The
        // separation is not cosmetic: a verifier taught to accept either secret would let anyone holding
        // the merchant key forge a platform event, and a platform event moves the platform's own money.
        //
        // The secret is required in production once the marketplace is on — the app refuses to boot without
        // it rather than run a marketplace whose merchant events all fail verification in silence.
        'webhook' => [
            'path' => env('BILLING_MARKETPLACE_WEBHOOK_PATH', 'billing/webhook/marketplace'),
            'secret' => env('BILLING_MARKETPLACE_WEBHOOK_SECRET'),
        ],

        // Giving a merchant an account at the provider and driving its hosted identity flow.
        'onboarding' => [
            // Which kind of provider account a merchant gets. This decides who runs the identity checks and
            // who absorbs a loss, and a provider will not change it once a merchant has onboarded — so an
            // unsupported value is refused at boot rather than defaulted.
            //
            //   express  — the provider owns onboarding, identity and the merchant's own dashboard. The
            //              default: the least the platform has to build, and the most it carries.
            //   standard — the merchant has a full account of their own with the provider, and a direct
            //              relationship with them. More capable for the merchant, less controllable here.
            //
            // This setting is also where the money risk is decided, which is not obvious from the names.
            // Measured against the live API on 2026-08-06 (pinned version 2025-08-27.basil), identical for
            // DE and US accounts, and readable on any account as `controller.fees.payer` and
            // `controller.losses.payments`:
            //
            //   express  — the platform pays the provider's processing fee, and the platform absorbs a
            //              chargeback. Neither is visible in a charge; both are properties of the account.
            //   standard — the merchant pays the fee, and a loss is not debited from the platform balance.
            //
            // So a platform on `express` nets its commission minus the provider's fee, and carries the
            // disputes. `billing.marketplace.fee` states a gross take rate; the package cannot
            // subtract a processing fee it does not know your pricing for. Price accordingly — that
            // difference is the whole margin on a small sale.
            'account_type' => env('BILLING_MARKETPLACE_ACCOUNT_TYPE', 'express'),
        ],

        // The go-live checklist that gates the switch above. `php artisan billing:marketplace:preflight`
        // prints it; with `enabled` true, an open blocking point refuses the boot and names itself.
        'preflight' => [
            // Points nobody can check from here — terms published, a registration filed — recorded as your
            // own dated, versioned statement. Keyed by checkpoint key, each entry:
            //
            //   'registrations.oss' => [
            //       'version'     => '2026-07',    // must match what the point currently requires
            //       'attested_at' => '2026-02-14', // the day it was actually done (YYYY-MM-DD, mandatory)
            //       'reference'   => '…',          // optional: where it is recorded on your side
            //   ],
            //
            // The version is the expiry: when a release changes what has to be attested, the requirement
            // moves, the recorded version stops matching, and the point goes red until somebody re-reads
            // and re-attests. An attestation that never expires is a tick nobody looks at twice.
            'attestations' => [],

            // Blocking points you deliberately proceed without, by checkpoint key. Reserved for a point
            // whose subject is your own jurisdiction or contract — the package cannot know that your
            // country has no equivalent obligation. A waived point is still evaluated and still prints why
            // it did not hold; it is demoted to a warning, never to a pass.
            //
            // Structural points cannot be waived: a driver does not learn to route money because its key is
            // in this list, so an entry naming one is reported as a failure rather than ignored.
            'waived' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Replacing the package's own models
    |--------------------------------------------------------------------------
    |
    | Not to be confused with `customer.model` above, which names your billable model. This
    | replaces one of the package's own models — an order, a subscription, an invoice record —
    | with your subclass, keyed by the package class, for your own relations, scopes or casts on
    | that row. The package then uses the subclass on every path: every query, every row it
    | writes, and the relations between its models.
    |
    | Your subclass inherits the package's table and its guards, and it has to keep both: several
    | of these rows are append-only records of money and tax, and the package writes them only
    | through its own paths. A class that does not exist, or does not extend the package class,
    | is ignored and the package class is used instead.
    |
    | Mapping a model that other rows point at polymorphically changes the type new rows record,
    | unless you register a morph map for it. The package reads both names wherever it compares
    | them, so older rows keep matching.
    |
    */

    'models' => [
        // \Pushery\Billing\Models\Subscription::class => \App\Models\Subscription::class,
        // \Pushery\Billing\Models\Order::class => \App\Models\Order::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | The connection the package's tables live on
    |--------------------------------------------------------------------------
    |
    | Null keeps every table of the package on the default connection. A host that keeps a
    | database per tenant switches the default connection once a tenant is initialized, while
    | these tables stay in the central database: name the central connection here, and every
    | model, query, transaction and schema lookup of the package runs on it, inside a tenant as
    | well. Run the package's migrations on the same connection.
    |
    */

    'database' => [
        'connection' => env('BILLING_DB_CONNECTION'),
    ],

];
