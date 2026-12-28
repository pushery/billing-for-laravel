---
name: billing-for-laravel
description: >
  Install, configure, and apply the Billing for Laravel package in a Laravel
  application — provider-neutral subscriptions, invoices, metered usage, dunning,
  tax and e-invoicing, Stripe-first.
license: MIT
metadata:
  author: "PUSHERY"
---

# Billing for Laravel

Use this skill when a Laravel application installs or integrates the
`pushery/billing-for-laravel` package. The full reference is at
<https://docs.pushery.com/billing-for-laravel/>. Reach for the package's public API,
and never re-implement what it already ships.

## Primary Goal

Apply the package's public API in the smallest correct way for the consuming
application. The billing core (models, webhooks, invoicing, tax, contracts) needs
no UI; the account-hub screens are optional and only render when Livewire is
installed.

## Workflow

### 1. Install

```bash
composer require pushery/billing-for-laravel
php artisan billing:install
```

`billing:install` publishes the config and registers the server-side tables (they
also load automatically). Point the package at your billable model with
`billing.customer.model`, or no webhook can find its subscription's owner.

### 2. Configure

Publish the configuration:

```bash
php artisan vendor:publish --tag=billing-config
```

The other groups have tags of their own: `billing-views` for the Blade views and `billing-lang` for
the translations. `--tag=billing` publishes every group at once.

The migrations load from the package as they are, and no tag publishes them. To keep them in your
application instead, call `\Pushery\Billing\BillingServiceProvider::ignoreMigrations()` in the
`register()` method of your `AppServiceProvider` and copy the files from
`vendor/pushery/billing-for-laravel/database/migrations/server` into `database/migrations` under their
own names. A migration a later release adds, which the upgrade guide names, is copied the same way.

Key settings in `config/billing.php`:

- `billing.enabled` — the master switch. `false` makes the whole surface disappear
  (a clean no-op façade), so a consumer can ship the package inert.
- `billing.owner` (`user` | `team`) — whether billing is owned by the acting user or
  its team.
- `billing.default` — the driver, `stripe` by default, or `mollie` or `shopify`, each with its credentials block.
- `billing.tax` — `none` | `provider` | `eu_oss`; the EU-OSS calculator is
  seller-country aware and only zero-rates a validated cross-border intra-EU B2B
  supply (never under-charges VAT).
- `billing.cache.state_store` — the cache store `billing:run` keeps the hold of a
  scheduled plan change in. Null is the default store, which a `cache:clear` in a
  deploy empties, and the next run then tries the change again. Where deploys
  clear the cache, name a store that shares no table, Redis database or
  directory with the default store.

### 3. Apply the public API

- Read state through the `Billing` facade and the published contracts — never query
  the package's tables directly.
- Business logic hangs off the package's domain events
  (`PaymentSucceeded`, `SubscriptionStateChanged`, `InvoiceFinalized`, …): listen,
  do not poll.
- Swap behavior by binding a contract (`TaxCalculator`, `UsageProvider`,
  `DiscountResolver`, `VatIdValidator`, …) to your own implementation; the defaults
  are safe, offline-capable no-ops.
- The webhook endpoint authenticates by signature; register your provider's webhook
  to `billing.webhook_path`.

## Commands

The service provider schedules the recurring commands, so run one of those by hand only to
catch up. Nothing is scheduled while `billing.enabled` is off. Options and exit codes are in
the command reference at <https://docs.pushery.com/billing-for-laravel/reference/commands>.

| Command | What it does |
| --- | --- |
| `billing:usage:flush` | Every minute: hands back expired usage holds and reports recorded usage to the provider that bills it |
| `billing:run` | Hourly: advances the recurring cycle (a no-op under Stripe, which drives its own) |
| `billing:cycles:reconcile` | Hourly at the half hour, where the package bills the cycles itself (Mollie): reads back the payment of each cycle that has waited in collection for longer than `--hours` (3 by default) and records where it stands, as its webhook would |
| `billing:dunning:advance` | Daily: walks the dunning ladder, with escalating warnings and late fees |
| `billing:dunning:remind` | Daily: reminds marketplace subscriptions in arrears that are still inside the cure window |
| `billing:dunning:expire` | Daily: expires marketplace subscriptions whose cure window ran out, with one final notice |
| `billing:cards:warn` | Daily: warns owners whose card is about to expire |
| `billing:trials:warn` | Daily: warns owners whose generic trial is about to end |
| `billing:subscriptions:warn` | Daily: reminds owners whose canceled subscription is about to end |
| `billing:price-changes:announce` | Daily: announces each declared price change once to every running subscription it reaches, with the day the new price holds from (none under Stripe, which prices its own invoices); a change of a kind of your own names `tiers` instead of `prices`, and where the application prices a subscription's lines itself it reads that day from `holdsFrom()` on `PriceChanges`; exits with 1 while a declared change breaks a rule |
| `billing:annual-terms:remind` | Daily: reminds customers whose annual term ends soon, and consumers of the monthly contract their year goes on as |
| `billing:annual-terms:arrange` | Once, after an update from 0.53.0 to 0.56.x with Stripe: arranges each consumer's annual term again where nothing that goes on past its period holds it; `--dry-run` names the subscriptions it would ask about |
| `billing:usage:reconcile` | Daily: reads the provider's usage totals back and alarms on drift; `--redrive` retries the rollups a flush gave up on |
| `billing:money-back:reconcile` | Daily where the driver reads them back: records refunds that failed or were canceled and chargebacks the bank reversed, which no webhook reports |
| `billing:accounts:reconcile` | Daily where `PaymentAccounts` implements `ListsPaymentAccounts`: records each payment of a Mollie payment account whose refund failed or was canceled, or whose chargeback was reversed, as `AccountPaymentChanged`, which no webhook reports |
| `billing:prune` | Daily: ages out stored webhook payloads and expired financial records |
| `billing:sync` | Reconciles subscriptions from the provider onto the local rows |
| `billing:webhooks:replay` | Re-drives webhook effects that failed (`--failed`), or runs an effect that can repeat again (`--rerun`) |
| `billing:doctor` | Checks the installation: host key type, missing tables, Stripe webhook endpoints, and the age of rate tables and series |
| `billing:meters:check` | Verifies that every configured usage meter exists and is active at the provider |
| `billing:erase {owner}` | Erases an owner's billing data |
| `billing:export {owner}` | Exports everything the package holds about one owner, as JSON |
| `billing:tier:grant {owner} {tier}` | Comps an owner onto a tier out of band, recorded on the audit trail |
| `billing:subscription:cancel {owner}` | Ends a subscription immediately, recorded on the audit trail |
| `billing:release-claim {order}` | Hands a stranded cycle back to the biller after checking the provider |
| `billing:vouchers:volume` | Announces voucher volume that has reached a supervisory threshold (scheduled where vouchers are on) |
| `billing:tax-holds:warn` | Daily: warns merchants who have not declared a tax standing that the deadline is approaching |
| `billing:filings:announce` | Daily: warns about filing obligations that fall due inside the notice window |
| `billing:exchange-rates:import` | Daily at 17:30 Europe/Berlin: fetches the central bank's exchange rates where the local rate store is on |
| `billing:protection:advance`, `billing:tax-holds:remind`, `billing:tax-holds:announce`, `billing:settlements:restate`, `billing:seller-data:escalate`, `billing:tax-status:reconcile` | Daily, with the marketplace on: buyer protection, tax attestations and holds, restated settlements, incomplete seller records and small-business limits |
| `billing:datev:export` | Exports a period of invoices as a DATEV EXTF booking batch |
| `billing:tax-return:export` | Exports a quarter's sales as tax-return lines, corrections included |
| `billing:recapitulative-statement:export` | Exports reverse-charged sales to businesses in other member states, per VAT ID |
| `billing:import-scheme-return:export` | Exports a month of import scheme sales as return lines, corrections included |
| `billing:deemed-supply-records:export` | Exports the records of the supplies of goods the platform is treated as making itself |
| `billing:platform-records:export` | Exports the records of the supplies the platform facilitated without being their supplier |
| `billing:reporting:run {year}` | Produces a reporting period's official record, refusing while it is implausible |
| `billing:reporting:file {year}` | Records that a produced record was actually submitted |
| `billing:filings:announce` | Daily: warns about filing obligations falling due soon |
| `billing:markets:record` | Writes down which markets changed standing, and by whom |
| `billing:rates:probe` | Asks the source whether the shipped VAT rates still match (off unless enabled) |
| `billing:tax-rates:check` | Asks the source what the rates should be and writes a proposal (off unless enabled) |
| `billing:tax-rates:corrections` | Names every invoiced period a dated rate taxes differently on its last day, in a country that binds the rate to the supply, for the correction in the return of that day (`--since=YYYY-MM-DD`) |
| `billing:tax-rates:announce-corrections` | Daily: dispatches `TaxRateCorrectionFound` once for each of those corrections per invoice and rate of the last day; run it right after the dated rate history learned a rate |
| `billing:tax-holds:remind` | Daily: reminds the creators whose tax attestation is due for renewal |
| `billing:tax-holds:announce` | Daily: tells the merchants whose tax attestation just expired |
| `billing:tax-holds:warn` | Daily: tells the merchants who never declared that the deadline is coming |
| `billing:tax-status:reconcile` | Daily: flips creators whose turnover has broken a small-business limit |
| `billing:settlements:restate` | Daily: issues again the settlements a corrected creator standing made wrong |
| `billing:exchange-rates:import` | Daily: fetches published exchange rates into the local store |
| `billing:exchange-rates:import-file` | Imports announced monthly averages from a file |
| `billing:exchange-rates:freeze-reporting` | Freezes the reporting rate onto a closed period's documents |
| `billing:exchange-rates:freeze-statement` | Freezes the recapitulative statement's rate onto a closed period's reverse-charged sales |
| `billing:marketplace:preflight` | Lists what still has to hold before a multi-merchant go-live |
| `billing:merchant:onboard {type} {id}` | Creates a merchant's connected account and prints the onboarding link |
| `billing:merchant:status` | Shows what each merchant account may do, and what the provider is still waiting for |
| `billing:merchant:refresh` | Asks the provider for merchant capabilities after a missed webhook |
| `billing:merchant:reopen {type} {id}` | Begins again with a merchant whose relationship had ended |
| `billing:merchants:reconcile` | Compares the merchant journal against what the provider says it moved |
| `billing:marketplace:retry-transfers` | Moves the merchant shares that failed to move after their sale was paid |
| `billing:protection:advance` | Releases or escalates buyer-protection holds whose deadlines have passed |
| `billing:seller-data:escalate` | Daily, marketplace only: reminds sellers whose record is incomplete, and applies or ends measures |

Every document keeps the seller it is written with. Before the seller changes, such as at a move, run
`billing:invoices:freeze-seller` once: it writes the seller onto the invoices, corrections and receipts that name none.
`--before=YYYY-MM-DD` takes only the documents issued before that day, and `--dry-run` only counts.

## Boundaries

- If the package is missing a capability, file it upstream rather than forking or
  re-implementing it locally — that is how the capability comes back for every
  consumer.
- Do not add billing tables, invoice-numbering, or tax logic in the app when the
  package already owns them; extend through the seams above.
