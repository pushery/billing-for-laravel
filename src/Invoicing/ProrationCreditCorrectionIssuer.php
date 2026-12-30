<?php

declare(strict_types=1);

namespace Pushery\Billing\Invoicing;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Pushery\Billing\Enums\InvoiceCorrectionKind;
use Pushery\Billing\Enums\InvoiceStatus;
use Pushery\Billing\Marketplace\SettlementCorrectionIssuer;
use Pushery\Billing\Models\CreditLedgerEntry;
use Pushery\Billing\Models\InvoiceRecord;
use Pushery\Billing\Support\CreditConsumption;
use Pushery\Billing\Support\DocumentLineTexts;

/**
 * The correcting document a redeemed proration credit owes the invoice it came out of.
 *
 * ## The tax question, decided
 *
 * A proration credit hands back part of the consideration for a period the customer paid for and did not
 * use. Nothing is refunded — the money stays here as spendable balance — so the reduction becomes real
 * only when that balance is actually spent. At that moment the consideration for the original supply has
 * been reduced, and § 17 Abs. 2 Nr. 2 UStG says the tax base of that supply is corrected: the old invoice,
 * not the new one the balance was set against.
 *
 * ## Why a document rather than a booking row
 *
 * The export could in principle emit a Haben line and be done. It must not, for two reasons that are not
 * about convenience. A correction that exists only as a figure in a ledger corrects nothing anybody can be
 * shown — the same sentence {@see SettlementCorrectionIssuer} opens with. And
 * the rate lives in the revenue account the row would name, which is resolved from the original invoice's
 * frozen tax characteristics; reaching for those from inside the export would put a document query in a
 * path that deliberately has none.
 *
 * As a document it costs the export nothing at all: the period batch reads every invoice of its window,
 * the marker flips to Haben because this row is a correction with a positive total, and the revenue
 * account resolves from the characteristics copied below.
 *
 * ## It is the first correction this package raises on its own decision — and that is argued, not assumed
 *
 * Every other correction here hangs on an outside fact: a provider webhook, an admin action, a consumer
 * call. The prepaid-term cancellation service states the reason it is a service
 * rather than a listener — the package cannot tell which cancellations owe anything back, and has no good
 * idempotency key for the ones that do.
 *
 * Neither holds here. What is owed is not a judgment: the FIFO replay names exactly which lots a spend
 * consumed and in what amounts. And the key is already in the schema — a credit ledger entry is
 * append-only, so its id identifies this redemption for as long as the books exist.
 *
 * ## What it refuses to do
 *
 * Correct a lot whose source invoice it cannot name. A proration credit carries one only when the reading
 * that produced it could point at exactly one paid invoice for the period, so the absence is a real state
 * rather than a defect. Guessing an invoice would put a tax correction against a document that did not
 * carry the supply, and guessing a rate would book it at the wrong one. The share stays reported instead —
 * {@see DatevPeriodBatch} states it — which is this package's standing answer: half-booked is worse than
 * unbooked.
 */
final readonly class ProrationCreditCorrectionIssuer
{
    public function __construct(private CreditNoteNumber $numbers) {}

    /**
     * Issue what this offset owes — one document per invoice a consumed proration credit came out of.
     *
     * The history is read here rather than handed in, and the read is the whole balance rather than a
     * period: a credit granted in March and spent in June is the ordinary case, and a replay that started
     * at the window would report this spend as having consumed nothing. One statement per redemption is
     * the right price — a redemption is a deliberate event, not a page render.
     *
     * @return list<InvoiceRecord> the documents raised, empty when the offset consumed nothing unpaid
     */
    public function issueFor(CreditLedgerEntry $offset): array
    {
        $history = CreditLedgerEntry::model()::query()
            ->where('owner_type', $offset->owner_type)
            ->where('owner_id', $offset->owner_id)
            ->where('currency', $offset->currency)
            ->orderBy('id')
            ->get()
            ->all();

        $issued = [];

        foreach ($this->owedPerInvoice($offset, array_values($history)) as $invoiceId => $minor) {
            $original = InvoiceRecord::model()::query()->whereKey($invoiceId)->first();

            if (! $original instanceof InvoiceRecord) {
                // The invoice the credit named is gone. Same answer as a credit with no source at all: the
                // share is reported rather than corrected against a document nobody can produce.
                continue;
            }

            $correction = $this->correct($offset, $original, $minor);

            if ($correction instanceof InvoiceRecord) {
                $issued[] = $correction;
            }
        }

        return $issued;
    }

    /**
     * How much this offset owes each source invoice, keyed by invoice id.
     *
     * Summed per invoice rather than emitted per lot: two proration credits from the same invoice are two
     * ledger entries and one supply, and two correcting documents against one invoice for one redemption
     * would read as two separate reductions to anybody adding them up.
     *
     * @param  list<CreditLedgerEntry>  $history
     * @return array<int|string, int>
     */
    private function owedPerInvoice(CreditLedgerEntry $offset, array $history): array
    {
        $owed = [];

        // Both names a source invoice can carry. A row written before a host mapped its own subclass in
        // `billing.models` names the package class; one written through that subclass names the subclass,
        // unless a morph map says otherwise. Asking only for the configured class would skip the credit of
        // every older invoice, and the correction it owes would silently never be issued.
        $invoiceTypes = array_values(array_unique([
            Relation::getMorphAlias(InvoiceRecord::class),
            InvoiceRecord::resolve()->getMorphClass(),
        ]));

        foreach (CreditConsumption::of($offset, $history) as $lot) {
            if ($lot->reason->booksAgainstMoney()) {
                // Paid credit. The redemption releases the liability it opened and corrects nothing: the
                // original sale is unchanged, somebody used what they had bought.
                continue;
            }

            $source = $lot->source;

            if ($source === null || ! in_array($source->type, $invoiceTypes, true)) {
                continue;
            }

            $owed[$source->id] = ($owed[$source->id] ?? 0) + $lot->amount->minorUnits;
        }

        return $owed;
    }

    /** One correcting document, or none when this offset already has one against this invoice. */
    private function correct(CreditLedgerEntry $offset, InvoiceRecord $original, int $minor): ?InvoiceRecord
    {
        // Keyed on the ledger entry and the invoice, which is the pair that identifies this correction: one
        // redemption can reduce two invoices, and the same invoice can be reduced again by a later one. The pair is
        // the event this document corrects, so it is its `correction_key`. `provider_id` stays empty: it names a
        // provider's own document, and this one is issued here.
        $correctionKey = sprintf('credit-offset:%d:%d', $offset->id, $original->id);

        // Asked before the number is drawn, so a repeated call burns nothing from the series. The unique index on
        // (`correction_key`, `credited_invoice_id`) is the backstop, on an invoice with a provider and on one
        // raised outside an order without.
        if (InvoiceRecord::model()::query()->where('correction_key', $correctionKey)->exists()) {
            return null;
        }

        $issuedAt = Carbon::now();
        $split = CorrectionTax::of($original, $minor);
        $locale = $original->languageOfItsDocuments();

        return InvoiceRecord::model()::query()->create([
            'provider' => $original->provider,
            'correction_key' => $correctionKey,
            ...[
                'owner_type' => $original->owner_type,
                'owner_id' => $original->owner_id,
                'number' => $this->numbers->next($issuedAt),
                'credited_invoice_id' => $original->id,
                'credited_invoice_number' => $original->number,
                // An amendment, never a cancellation. A null here renders as EN 16931 type 381, which says
                // the original is void in full — and this reduces part of a supply that still stands.
                'correction_kind' => InvoiceCorrectionKind::Amendment,
                // Positive, because the document type carries the direction and a minus sign would state
                // something else. The export's marker reads `isCorrection()` against this sign.
                'total_minor' => $minor,
                // The reduction is a share of what was paid, so it states its net and its tax at the rate of the
                // invoice it corrects: § 17 corrects the tax as well as the base. Stated as net alone, it told the
                // return to reduce the base by the gross and the tax by nothing.
                'subtotal_minor' => $split?->net,
                'tax_minor' => $split?->tax,
                'currency' => $original->currency,
                'locale' => $locale,
                // The frozen characteristics of the supply being reduced, copied rather than re-derived.
                // They are what the revenue account is resolved from, and a correction shares the tax
                // position of the supply it corrects — determining it again here would be a second opinion
                // about a question that was settled when the original was issued. All of it, from the one
                // list that names it, not the three columns the revenue account happened to need.
                ...$original->taxPosition(),
                // The period of the supply being reduced, so the correction says which one became cheaper, and none
                // where the invoice states none.
                'service_period_start' => $original->service_period_start,
                'service_period_end' => $original->service_period_end,
                'status' => InvoiceStatus::Refunded,
                'issued_at' => $issuedAt,
                // The correction names the parties of the invoice it reduces. The seller may have moved since, and
                // only where that invoice names none does the correction freeze today's.
                'seller' => $original->seller,
                'buyer' => $original->buyer,
                'lines' => [[
                    'description' => DocumentLineTexts::forReductionOfConsideration($original->number, $locale),
                    'quantity' => 1,
                    'unit_price_minor' => $split->net ?? $minor,
                    'total_minor' => $minor,
                    'currency' => $original->currency,
                    'type' => 'credit',
                    ...($split instanceof CorrectionTax ? ['net_minor' => $split->net, 'tax_rate' => $split->rate] : []),
                ]],
            ],
        ]);
    }
}
