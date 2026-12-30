<?php

declare(strict_types=1);

namespace Pushery\Billing\Models\Concerns;

use Illuminate\Support\Facades\Config;
use Pushery\Billing\Enums\DocumentSeries;
use Pushery\Billing\Enums\SellerOfRecordPosture;
use Pushery\Billing\Enums\SupplyRegime;
use Pushery\Billing\Invoicing\Guards\ChargeClaimKeyDeriver;
use Pushery\Billing\Invoicing\Guards\ImmutableIssuedInvoiceGuard;
use Pushery\Billing\Invoicing\Guards\MarginStatesNoTaxGuard;
use Pushery\Billing\Invoicing\Guards\RegimePostureGuard;
use Pushery\Billing\Invoicing\Guards\SellerMatchesPostureGuard;
use Pushery\Billing\Invoicing\Guards\TaxWithoutBasisGuard;
use Pushery\Billing\Marketplace\DocumentRoleGuard;

/**
 * What the package does to every invoice record as it is written, changed and announced.
 *
 * @internal
 */
trait AppliesInvoiceRules
{
    /**
     * GoBD immutability: an issued invoice's content must not change once recorded. The status (the payment
     * state — open → paid → …) may still transition, and the buyer / credited-invoice links are allowed to
     * reconcile (a credit note persisted before its original is stored later backfills the original's frozen
     * buyer and local id). But the number, the amounts, the currency, the tax treatment, the issue date and
     * the line items are frozen: any code path that dirties one of them on an existing row is rejected.
     *
     * Not `booted()`, because a subclass replaces that method when it writes its own.
     */
    protected static function bootAppliesInvoiceRules(): void
    {
        // Seven delegations, and that shape is the point. A rule written here as a closure could only be
        // exercised by saving a real row against a real database. A rule that expensive to reach is a rule
        // whose edge cases do not get written, and the ungiven edge cases are the ones that come back as
        // defects.
        //
        // Registered here rather than in an observer so no second caller — a job, a console command,
        // consumer code writing its own document — can route around them. What moved is where the rules
        // live, not where they are enforced.

        // The regime and the posture are one decision seen twice, checked at creation because that is the
        // only moment either can be wrong: both columns are frozen afterwards.
        self::creating(static function (self $invoice): void {
            $regime = $invoice->supply_regime;
            $posture = $invoice->seller_posture;

            if ($regime instanceof SupplyRegime && $posture instanceof SellerOfRecordPosture) {
                new RegimePostureGuard()->assertCoherent($regime, $posture);
            }
        });

        // Which document holds the exclusive claim on a settled charge. Assigned rather than defaulted: any
        // value a caller passed is overwritten, because a column deciding whether a duplicate is possible
        // must not be settable.
        self::creating(static function (self $invoice): void {
            $invoice->setAttribute('charge_claim_key', new ChargeClaimKeyDeriver()->keyFor(
                $invoice->settled_charge_reference,
                $invoice->provider,
                coversAPeriod: $invoice->settlement_period !== null,
                isReissue: $invoice->reissue_of_invoice_id !== null,
                isCorrection: $invoice->credited_invoice_id !== null,
                isReplacement: $invoice->restates_invoice_id !== null,
            ));
        });

        // The seller a document names against the posture it carries. Skipped where no seller was
        // snapshotted, so a single-seller row is untouched, and where the document states the seller and the
        // posture of the one it refers to: that pair was judged when that document was written, under the
        // name the platform had then, which may have changed since.
        self::creating(static function (self $invoice): void {
            $posture = $invoice->seller_posture;
            $seller = $invoice->getAttribute('seller');
            $company = Config::get('billing.company');

            if ($posture instanceof SellerOfRecordPosture && is_array($seller) && ! self::repeatsTheSellerItRefersTo($invoice, $posture, $seller)) {
                new SellerMatchesPostureGuard()->assertMatches($posture, $seller, is_array($company) ? $company : []);
            }
        });

        // The document's role against the sale's regime. Keyed on the regime rather than the posture: a
        // self-billed invoice names the creator as seller, which reads as "not the platform", so the posture
        // is not a clean key for a creator-facing document's role.
        self::creating(static function (self $invoice): void {
            $regime = $invoice->supply_regime;
            $series = $invoice->document_series;

            if ($regime instanceof SupplyRegime && $series instanceof DocumentSeries) {
                new DocumentRoleGuard()->assertPermitted($regime, $series);
            }

            // And that a tax figure has something behind it. Checked on CREATE rather than in the issuers,
            // because there are seven of them and the next one is written by somebody who has not read this
            // paragraph — the table is the one place every document must pass through.
            new TaxWithoutBasisGuard()->assertHasBasis($invoice);

            // And that a margin-taxed document states no tax. On create for the same reason: the package
            // issues no such document itself, so every one comes from consumer code, and a stated tax on a
            // frozen row can only be canceled, never corrected.
            new MarginStatesNoTaxGuard()->assertStatesNoTax($invoice);
        });

        // The language the document is written in, decided once, when it is created: its owner's preferred language
        // where the owner names one, the application's otherwise. A caller that knows better passes its own.
        self::creating(static function (self $invoice): void {
            $invoice->forceFill(['locale' => $invoice->locale ?? self::languageOfANewDocument($invoice)]);
        });

        // The seller the document names, frozen as it is written, where the caller names none. Read from the
        // resolver on every rendering instead, a document would name whoever sells then, and every issued one
        // would move with the company. Registered after the guard of the posture, so its verdict stays as it
        // was: it judges the sellers callers state. After every guard, so the application is asked about a
        // document that passed them, although it has no id yet.
        self::creating(static function (self $invoice): void {
            if (! $invoice->namesASeller($invoice->getAttribute('seller'))) {
                self::freezeCurrentSeller($invoice);
            }
        });

        // The application's note on a document the package issues, asked for once. After the language, which it is
        // worded in, and after the seller, so the application reads a document that is otherwise complete.
        self::creating(static function (self $invoice): void {
            if (($invoice->note ?? '') === '' && $invoice->locallyGenerated()) {
                self::freezeCurrentNote($invoice);
            }
        });

        // And what an issued document may no longer change.
        self::updating(static function (self $invoice): void {
            new ImmutableIssuedInvoiceGuard()->assertUnchanged($invoice);
        });

        // Every document the package issues is announced, whoever writes it, an application's own write through the
        // model included. A document mirrored from a provider carries the provider's id and is announced by the
        // provider's event instead.
        self::created(static function (self $invoice): void {
            if ($invoice->locallyGenerated()) {
                self::announceIssued($invoice);
            }
        });
    }
}
