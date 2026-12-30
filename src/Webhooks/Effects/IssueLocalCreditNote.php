<?php

declare(strict_types=1);

namespace Pushery\Billing\Webhooks\Effects;

use Illuminate\Support\Carbon;
use Pushery\Billing\Contracts\DedupesOnReference;
use Pushery\Billing\Enums\InvoiceStatus;
use Pushery\Billing\Events\AddonRefunded;
use Pushery\Billing\Events\BillingDomainEvent;
use Pushery\Billing\Invoicing\CorrectionTax;
use Pushery\Billing\Invoicing\CreditNoteNumber;
use Pushery\Billing\Invoicing\LocalInvoiceCredit;
use Pushery\Billing\Models\InvoiceRecord;
use Pushery\Billing\Support\BillingConnection;
use Pushery\Billing\Support\DocumentLineTexts;
use RuntimeException;

/**
 * Issues the credit note for money refunded against a locally raised invoice.
 *
 * A provider that issues its own documents also announces the correction — Stripe sends
 * `credit_note.created`, and {@see PersistInvoiceCorrection} stores it. A local engine raised the invoice
 * itself, so nobody will announce anything: without this, a refunded cycle leaves the books overstating
 * turnover. The charge is recorded, the money going back is not, and the debit has no matching credit.
 *
 * ## It selects itself, rather than being wired per driver
 *
 * The effect acts only where the refunded payment leads to an invoice this package raised (one carrying an
 * `order_id`). A Stripe invoice has none, so the effect does nothing there and the provider's own
 * correction stands — no driver name appears anywhere in the decision.
 *
 * ## The amounts are positive, and that is not a detail
 *
 * A correcting document states what is being credited; its document type inverts the accounting direction,
 * not a minus sign. EN 16931 is explicit about it, and {@see PersistInvoiceCorrection} already follows the
 * same rule for the provider path — a credit note with negative amounts would be a different document
 * saying something else, and the two paths would disagree about a customer's own books.
 *
 * ## Idempotency rides on the cumulative figure
 *
 * The refund event carries the cumulative amount refunded against that payment, so a redelivery repeats
 * the same value and converges to one row, while a second, larger refund produces a genuinely different
 * key. That is the same discipline the webhook backbone uses elsewhere and it is why no refund id is
 * needed: a provider that pings a bare resource id has none to give.
 *
 * ## What it will not do
 *
 * Credit more than the invoice states. A cumulative figure that exceeds the original — a provider bug, a
 * manual adjustment out of band, or an invoice reissued smaller — is capped rather than trusted. Credit
 * notes summing beyond their invoice is the one shape an auditor reads as fabricated. What an amendment has
 * already taken off the invoice, after a change to a cheaper plan, is not there to be credited again, and it
 * is not counted as money that went back either.
 */
final readonly class IssueLocalCreditNote implements DedupesOnReference
{
    public function __construct(private CreditNoteNumber $numbers) {}

    public function __invoke(AddonRefunded $event): void
    {
        $invoice = LocalInvoiceCredit::invoiceFor($event->paymentReference);

        if (! $invoice instanceof InvoiceRecord) {
            return;
        }

        // One transaction holding the invoice row, because the delta below is a read-modify-write over an
        // aggregate and the effect backbone does not serialize this for us. Two genuinely different refunds
        // against one payment arrive with two different cumulative figures, so they get two different claims
        // and run in two parallel transactions: under READ COMMITTED neither sees the other's uncommitted
        // note, both read nothing credited yet, and both state their own cumulative figure. 7.50 then 20.00
        // against a 20.00 invoice is 27.50 again — the exact sum the delta exists to prevent, arriving
        // through concurrency instead of through arithmetic, and the differing keys cannot catch it.
        //
        // The invoice is the mutex, not the notes: the notes are what is being counted, and a lock over
        // rows that do not exist yet holds nothing back. The row's contents are not read for anything. The
        // notes are read under a lock afterwards all the same, for what that read sees rather than for what it
        // holds back: see {@see LocalInvoiceCredit}.
        //
        // Dedup on the payment reference alone would serialize them too, and would be wrong: a handled claim is
        // never re-claimed, so the second refund would be dropped rather than credited. The claim names the
        // cumulative figure as well for that reason (see dedupReference()).
        //
        // `HandleWebhookEffect` already runs every effect inside a transaction, and nested this is a
        // savepoint — the OUTER transaction then owns the lock and releases it when the note commits, which
        // is exactly what is wanted. Written here so it holds when the effect is invoked directly too.
        BillingConnection::connection()->transaction(function () use ($event, $invoice): void {
            InvoiceRecord::model()::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

            $this->issueAgainst($event, $invoice);
        });
    }

    /** The decision and the document, both inside the caller's lock on the invoice. */
    private function issueAgainst(AddonRefunded $event, InvoiceRecord $invoice): void
    {
        // The event carries the provider's cumulative refunded total, so a second partial refund arrives as
        // a larger figure rather than as its own amount. A note for the cumulative figure is therefore the
        // second note stating the whole refund again: 7.50 then 20.00 against a 20.00 invoice is 27.50 of
        // issued, numbered, immutable credit notes for 20.00 of refunded money.
        //
        // What each note states is the delta — what this refund added to what has already been credited.
        // The notes then sum to exactly what was refunded, which is the property an auditor reads them for,
        // and the class docblock names the alternative as the one shape that reads as fabricated.
        //
        // Credited means what the invoice stands credited at for money that went back: an invoice that charged a
        // credited amount again after a reversed chargeback took that amount back, so a refund afterwards is money
        // going back once more. An amendment is not such money, and only limits how much can still be credited.
        $cumulative = min($event->cumulativeRefunded->minorUnits, $invoice->total_minor);
        $credit = LocalInvoiceCredit::of($invoice);
        $credited = min($cumulative, $credit->creditableForMoneyBack()) - $credit->standing();

        if ($credited <= 0) {
            return;
        }

        $split = CorrectionTax::of($invoice, $credited);

        // Keyed on the cumulative figure, not the delta. That is what a redelivery repeats — the same
        // cumulative total arriving twice is the same news — while two genuinely different refunds that
        // happen to add the same amount are different news and must each get their note.
        //
        // Once an invoice charged a credited amount again, the same cumulative figure can come round a second time: a
        // payment refunded in full, its chargeback reversed, and the customer refunded in full later. That is new news,
        // so the key names what had been charged again by then. A key from before any such invoice stays as it was.
        //
        // Beside a reduction the key names the reductions as well. Up to 0.80 a reduction counted as credited already,
        // so a note written there can state less than what went back, under the key of the cumulative figure. The
        // missing part needs a key of its own, or the unique index would refuse it on every report of that figure.
        //
        // It is the event the note corrects, so it is the note's `correction_key`, unique together with the invoice.
        // `provider_id` stays empty: it names a provider's own document, and this one was issued here.
        $correctionKey = sprintf('%s:credited:%d', $event->paymentReference, $cumulative)
            .($credit->reinstated > 0 ? sprintf(':after:%d', $credit->reinstated) : '')
            .($credit->reduced > 0 ? sprintf(':beside:%d', $credit->reduced) : '');

        // No `exists()` pre-check, and its absence is the point. One stood here and became unreachable the
        // moment a note started stating the delta: a redelivery repeats a cumulative figure that has
        // already been credited, so `$credited` is zero or less and the guard above returns before this line.
        // Every note this writes brings the standing amount to its cumulative figure, or to what the
        // reductions leave of the invoice where that is less. Reductions only add up, an invoice charging a
        // credit again changes the key (above), and the invoice row is held while the sums are read. A note
        // that an earlier version wrote beside a reduction can state less than that. Its key names no
        // reductions, so the note for the rest does not collide with it.
        //
        // Nothing is lost by dropping it. The delta guard sits before the number is drawn, so a redelivery
        // still burns nothing from the sequence, and the unique index on (correction_key, credited_invoice_id) is
        // the backstop if the reasoning above is ever wrong: a duplicate raises rather than issues a second
        // numbered document. What is gained is that a branch no run can enter stops looking like a guard.
        $issuedAt = Carbon::now();
        $locale = $invoice->languageOfItsDocuments();

        InvoiceRecord::model()::query()->create([
            'provider' => $invoice->provider,
            'correction_key' => $correctionKey,
            ...[
                'owner_type' => $invoice->owner_type,
                'owner_id' => $invoice->owner_id,
                'number' => $this->number($issuedAt),
                'credited_invoice_id' => $invoice->id,
                'credited_invoice_number' => $invoice->number,
                'total_minor' => $credited,
                // The refund reduces a gross amount, so the note states its net and its tax at the rate of the
                // invoice it corrects. Stated as net alone, it told the return to reduce the base by the gross
                // and the tax by nothing.
                'subtotal_minor' => $split?->net,
                'tax_minor' => $split?->tax,
                'currency' => $event->cumulativeRefunded->currency,
                'locale' => $locale,
                // The frozen tax position of the supply being reduced, copied rather than left null.
                //
                // These three are exactly what `DatevExport::fanRevenueAccount()` resolves the revenue
                // account from, and the accounts are Automatikkonten -- the export writes no BU key on
                // purpose, so DATEV derives the VAT rate from the account. Left null, `tax_rate_bps === 700`
                // is false and every credit note landed on the standard revenue account: a note against a
                // 7 % supply reduced 19 % of tax, and one against an OSS sale reduced domestic tax instead
                // of the destination country's.
                //
                // Nothing goes red when that happens. The amount is right, the file is well-formed, and the
                // batch balances against itself -- the difference first appears in a VAT return.
                //
                // Copied, never re-derived: a correction shares the tax position of the supply it corrects,
                // and determining it again here would be a second opinion about a question that was settled
                // when the original was issued. The whole position, from the one list that names it: this
                // carried the rate and the one-stop-shop fields alone for a while, and a credit note against
                // a reverse-charged sale then read as a domestic one wherever it was read.
                ...$invoice->taxPosition(),
                // The period of the supply being reduced, so the note says which one became cheaper, and none where
                // the invoice states none.
                'service_period_start' => $invoice->service_period_start,
                'service_period_end' => $invoice->service_period_end,
                'status' => InvoiceStatus::Refunded,
                'issued_at' => $issuedAt,
                // The note names the parties of the invoice it reduces. The seller may have moved since, and only
                // where that invoice names none does the note freeze today's.
                'seller' => $invoice->seller,
                'buyer' => $invoice->buyer,
                'lines' => [[
                    'description' => DocumentLineTexts::forRefund($invoice->number, $locale),
                    'quantity' => 1,
                    'unit_price_minor' => $split->net ?? $credited,
                    'total_minor' => $credited,
                    'currency' => $event->cumulativeRefunded->currency,
                    'type' => 'credit',
                    ...($split instanceof CorrectionTax ? ['net_minor' => $split->net, 'tax_rate' => $split->rate] : []),
                ]],
            ],
        ]);
    }

    /**
     * A credit note carries its own number from the one credit-note series.
     *
     * The prefix and the width live in {@see CreditNoteNumber}, which the § 17 correction draws from as well. Two
     * copies of a format string are the pair that stays identical until somebody changes one, and both halves
     * would go on producing perfectly valid numbers while the series quietly forked.
     */
    private function number(Carbon $issuedAt): string
    {
        return $this->numbers->next($issuedAt);
    }

    /**
     * Once per refunded state of the payment: the payment, its cumulative refunded total and why it came back.
     *
     * The event carries the cumulative figure, so a redelivery repeats it and a further refund raises it. Keyed on
     * the delivery instead, a provider that pings every change to a payment under one key had its second refund
     * dropped as a duplicate of the first: Mollie does, because a refund leaves the payment `paid`. The reversal,
     * the credit note and the access revocation all name it through {@see AddonRefunded::stateReference()}, so the
     * three effects on this event agree about what "the same refund" means.
     */
    public function dedupReference(BillingDomainEvent $event): string
    {
        if (! $event instanceof AddonRefunded) {
            throw new RuntimeException('IssueLocalCreditNote only handles AddonRefunded events.');
        }

        return $event->stateReference();
    }
}
