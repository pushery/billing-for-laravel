<p align="center">
  <a href="https://github.com/pushery/billing-for-laravel">
    <img src="https://raw.githubusercontent.com/pushery/billing-for-laravel/main/art/header.png" alt="Billing for Laravel" width="100%">
  </a>
</p>

# Billing for Laravel

[![Latest Version](https://img.shields.io/packagist/v/pushery/billing-for-laravel.svg)](https://packagist.org/packages/pushery/billing-for-laravel)
[![PHP Version](https://img.shields.io/packagist/dependency-v/pushery/billing-for-laravel/php.svg)](https://packagist.org/packages/pushery/billing-for-laravel)
[![Laravel Versions](https://badge.laravel.cloud/badge/pushery/billing-for-laravel?style=flat)](https://packagist.org/packages/pushery/billing-for-laravel)
[![License](https://img.shields.io/packagist/l/pushery/billing-for-laravel.svg)](LICENSE)

[![Tests: Pest 5](https://img.shields.io/badge/tests-Pest%205-8BC34A.svg)](https://pestphp.com)
![Coverage: 100%](https://img.shields.io/badge/coverage-100%25-brightgreen.svg)
![Type coverage: 100%](https://img.shields.io/badge/types-100%25-brightgreen.svg)
[![PHPStan: level 10](https://img.shields.io/badge/PHPStan-10-blue.svg)](https://phpstan.org)
[![Code style: Pint](https://img.shields.io/badge/code%20style-pint-orange.svg)](https://laravel.com/docs/pint)
![Tested on: PostgreSQL + MySQL](https://img.shields.io/badge/tested%20on-PostgreSQL%20%2B%20MySQL-336791.svg)

Provider-neutral billing for Laravel: subscriptions, invoices, metered usage, dunning, tax and e-invoicing. Three drivers, one set of contracts.

Everything crosses a small set of contracts, so your app talks to _billing_ — not to a provider. **Stripe** runs the subscription cycle on its own side, behind a hosted checkout. **Mollie** establishes a mandate through a first payment and this package runs the cycle itself, which is the path any provider without a native subscription API takes. **Shopify** bills the merchants of an app the Shopify App Store sells. Your application code does not change between them; `billing.default` does. The marketplace, for platforms where other people sell through your app, runs on Stripe only.

## Highlights

- **Two-layer, provider-neutral core** — `PaymentRails` (moves money, stores mandates) and `BillingEngine` (the recurring cycle). Money crosses the boundary as a `Money` value object, never a raw provider response.
- **Subscriptions** — in-app upgrade/downgrade **swap** with a proration **preview**, cancel-into-grace, resume, and immediate cancel — the client submits a tier _key_, never a price (anti-price-injection).
- **Account hub** — a publishable Livewire hub (overview, subscription, change-plan, payment methods, invoices, usage, payment recovery, danger zone) with config-driven routes and a self-contained Blade view set. Drop a `<x-billing::banner />` into your layout to surface a failed payment, a lapsing grace period or a trial about to end. Screens of your own read an owner's state through `OwnerSubscriptionState`, the reader the hub itself asks.
- **Webhooks** — an idempotent, signature-verified backbone whose default effects come registered (plan-sync, add-on credit, dunning notice, invoice persistence), and a fail-loud webhook-secret guard.
- **Usage-based billing** — charge a base fee _plus_ what a customer actually used, with a retry that cannot double-bill, an outage that cannot silently lose revenue, oversell-safe reserve/work/settle metering, quota policies, and prepaid units that never expire.
- **Entitlements & seats** — a separate `License` gate for what a tier _unlocks_ (feature grants + numeric limits), independent of what it costs, plus team seats and a User-XOR-Team owner model.
- **Dunning, suspension & tax** — a config-driven multi-level dunning ladder, a per-surface `423 Locked` suspension gate driven by a stored delinquency clock (outage-safe), and provider tax (Stripe Tax) on the invoice with a pluggable `TaxCalculator` seam for a local computation path.
- **E-invoicing** — dependency-free **EN 16931** writers in both syntaxes (**XRechnung** UBL and **ZUGFeRD / Factur-X** CII), an optional hybrid **PDF/A-3** embed, and a **DATEV** (EXTF Buchungsstapel) export.
- **Issued documents keep their seller** — a move or a rename changes only what is written afterwards. For documents written before this, run `php artisan billing:invoices:freeze-seller` once before you change `billing.company` (`--before=YYYY-MM-DD` takes only the documents issued before that day, `--dry-run` only counts).
- **Security-first** — a `billing.enabled` master switch that makes the whole surface disappear, a scoped Content-Security-Policy for the hub, a fail-closed money-eligibility gate, and card capture that happens on the provider's own hosted page, so no card data ever touches your app (PCI SAQ-A).

## Requirements

- PHP 8.4+ (tested on 8.4.27, 8.5.x and 8.6.x)
- Laravel 13+

Tested on PostgreSQL 18.7 and MySQL 8.4.13, the databases Laravel Cloud runs (serverless Postgres and MySQL 8.4 LTS). The fast suite runs on SQLite.

## Installation

```bash
composer require pushery/billing-for-laravel
php artisan billing:install
php artisan migrate
```

The service provider is registered through package discovery. The Stripe driver is the default and builds on [Cashier](https://laravel.com/docs/billing), so set your Stripe keys (`STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`) as usual.

For Mollie, set `BILLING_DRIVER=mollie` and `BILLING_MOLLIE_API_KEY`, and install its SDK — `composer require mollie/mollie-api-php`. It is a suggestion rather than a requirement on purpose: an install that never selects that driver would otherwise carry an HTTP client it never calls.

For an app the Shopify App Store sells, set `BILLING_DRIVER=shopify` and `BILLING_SHOPIFY_CLIENT_SECRET`: Shopify then bills your merchants itself, and the package opens their subscriptions there and follows them through Shopify's webhooks. The [Shopify guide](https://docs.pushery.com/billing-for-laravel/guides/shopify) covers the shop domain and the access tokens it needs.

> **Billable model isn't `App\Models\User`?** Set `BILLING_CUSTOMER_MODEL` **before** you run `billing:install`, or it adds the billing columns to `users`. See the [installation guide](https://docs.pushery.com/billing-for-laravel/single-seller/installation) for the full detail.

## Documentation

The full documentation lives at **[docs.pushery.com/billing-for-laravel](https://docs.pushery.com/billing-for-laravel/)** — start there. (It is published as a site rather than carried in the repository, so these links point outward and an installed package stays unchanged.)

- **New here?** [Choosing your setup](https://docs.pushery.com/billing-for-laravel/choosing-your-setup), then the [guide](https://docs.pushery.com/billing-for-laravel/#the-guide) (installation → configuration → subscriptions → usage → invoicing → …).
- **Reference:** [configuration](https://docs.pushery.com/billing-for-laravel/reference/configuration) · [commands](https://docs.pushery.com/billing-for-laravel/reference/commands) · [events](https://docs.pushery.com/billing-for-laravel/reference/events) · [contracts](https://docs.pushery.com/billing-for-laravel/reference/contracts) · [database](https://docs.pushery.com/billing-for-laravel/reference/database)
- **Guides:** [migrating from Cashier](https://docs.pushery.com/billing-for-laravel/guides/migrating-from-cashier) · [migrating from your own billing code](https://docs.pushery.com/billing-for-laravel/guides/migrating-from-custom-billing) · [testing](https://docs.pushery.com/billing-for-laravel/guides/testing) · [upgrading](https://docs.pushery.com/billing-for-laravel/guides/upgrading) · [troubleshooting](https://docs.pushery.com/billing-for-laravel/guides/troubleshooting)
- **Compliance:** [invariants](https://docs.pushery.com/billing-for-laravel/compliance/invariants) · [retention & erasure](https://docs.pushery.com/billing-for-laravel/compliance/retention-and-erasure) · [security](https://docs.pushery.com/billing-for-laravel/compliance/security)

## Security

The card is captured on the provider's own hosted page, so no card data ever touches your app (PCI SAQ-A), and the webhook backbone refuses to boot in production without a signing secret. A payment a live account makes in test mode, such as a probe through its OAuth access, moves no money: its `AccountPaymentChanged` reaches only an effect that implements `ReceivesTestPaymentsOfALiveAccount`, and `isTestPaymentOfALiveAccount()` tells your own listeners. Please review the [security policy](SECURITY.md) and report vulnerabilities privately rather than opening a public issue.

## Built by PUSHERY

This package is built and maintained by [PUSHERY](https://www.pushery.com) — a Berlin-based studio building Laravel applications, SaaS products, and open-source tools.

Building a Laravel UI? [WireKit](https://www.wirekit.app) is PUSHERY's open-source Livewire component kit. Browse the rest of our work at [pushery.com](https://www.pushery.com).

## License

The MIT License (MIT). See [LICENSE](LICENSE) for details.
