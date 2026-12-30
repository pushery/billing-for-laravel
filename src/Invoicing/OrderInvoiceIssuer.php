<?php

declare(strict_types=1);

namespace Pushery\Billing\Invoicing;

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Pushery\Billing\Contracts\BuyerPartyResolver;
use Pushery\Billing\Contracts\GuardsInvoices;
use Pushery\Billing\Enums\InvoiceStatus;
use Pushery\Billing\Enums\TaxArchetype;
use Pushery\Billing\Enums\TaxExemptionReason;
use Pushery\Billing\Events\InvoiceNotIssued;
use Pushery\Billing\Models\InvoiceRecord;
use Pushery\Billing\Models\Order;
use Pushery\Billing\Models\OrderItem;
use Pushery\Billing\Support\BillingConnection;
use Pushery\Billing\ValueObjects\Money;
use Throwable;

/**
 * Raises the invoice for an order a local engine just collected.
 *
 * A provider-driven driver never needs this: Stripe issues the document and the package copies it. A
 * local engine has no such source — it has an order, its lines, and the money it took — so the invoice is
 * raised here or it does not exist. Until it did not, and the invoices screen was empty for every local
 * driver while the money moved perfectly well.
 *
 * ## The lines are copied, never referenced
 *
 * An invoice states what was sold at the moment it was sold. Referencing the order's rows would let a
 * later price change, a corrected description or a deleted line rewrite a document that was already
 * issued — silently, and for every historical invoice at once. So the lines are frozen into the record's
 * own JSON, and the order can afterwards be whatever it becomes.
 *
 * ## The document states the supply, and credit is part of what paid for it
 *
 * The order's total is what the provider was asked to collect, lower by whatever credit the cycle spent. The
 * document states the price of what was supplied: the order's lines without the credit ({@see OrderSupply}), taxed
 * on that gross. The credit settles part of it, as the provider's payment settles the rest, which is also how a
 * provider's own invoice states a customer balance.
 *
 * ## One invoice per order, enforced by the database
 *
 * A cycle can be processed more than once. Invoice numbers are unique and immutable, so a duplicate is
 * not a mess to tidy up later — it is a second numbered document asserting a charge that happened once.
 * The unique constraint on `order_id` is what makes the second attempt lose, and the number it drew goes
 * back with it, because {@see issue()} writes the document in a transaction of its own. The insert is
 * attempted rather than checked-then-inserted, because between a check and an insert is exactly where a
 * concurrent run fits.
 *
 * ## The tax and the net are stated only where they were established
 *
 * A driver whose provider does not determine tax (`supportsProviderTax: false`) has no result to copy, and
 * zero is not the absence of a claim — it is the claim that no tax was due. So `tax_minor` is never
 * defaulted to zero.
 *
 * {@see OrderTaxBasis} determines it where the basis exists, and refuses where it does not. When it
 * answers, the document freezes the whole basis beside the figure — archetype, place of supply, rate band,
 * exemption, destination and the period supplied — which is what makes the figure defensible years later
 * and what {@see Guards\TaxWithoutBasisGuard} insists on.
 *
 * When it refuses, the net is null too, not equal to the total. A subtotal equal to the total is the same
 * kind of claim as a zero tax: it says the supply was untaxed. True under a small-business regime or an
 * exemption, false under a taxable supply, and nobody determined which. The argument that makes zero
 * unacceptable makes this unacceptable for exactly the same reason, one column over.
 *
 * The page sees no difference between the two, since `InvoiceDocumentRenderer` falls back to
 * `total_minor - (tax_minor ?? 0)`. The e-invoice does: the lines of a document without a basis state no net, and
 * {@see Concerns\NormalizesInvoiceModel} then writes none, except for the sale of a multi-purpose voucher, which it
 * states as outside the scope of VAT.
 *
 * ## The buyer is frozen like the lines
 *
 * A document raised without asking who the customer is names nobody. For a consumer that is often enough;
 * for a business it is not, and a reverse-charged invoice without the buyer's VAT ID states a zero rate it
 * cannot support. So the buyer is snapshotted when the invoice is raised: the
 * name and address the application gives through {@see BuyerPartyResolver}, and the VAT ID and country the
 * tax was decided on. The rendered document and the e-invoice both read the snapshot, so they name the same
 * buyer.
 *
 * ## A basis that fails costs the document, and says so
 *
 * A refusal and a failure are different answers. A refusal means nothing establishes a tax, and the document states
 * none. A failure, such as a misconfigured archetype or a query that fails, means nobody knows whether a tax was
 * due, and a numbered invoice that states none for a taxable supply is not a complete one: once issued, it can
 * only be canceled and issued again. So a failure ends the issuing before a number is drawn, as a failure to write
 * the document does. Both are reported and announced as {@see InvoiceNotIssued}, and the order stays without an
 * invoice until {@see issue()} runs for it again.
 *
 * ## An application may refuse the invoice
 *
 * {@see GuardsInvoices} is asked about the invoice once its row is written, before the transaction commits, so it
 * sees the document whole.
 * Where it throws, the row and its number go back with the transaction, and the refusal is reported and announced as
 * a failure to write the document is.
 */
final readonly class OrderInvoiceIssuer
{
    public function __construct(
        private InvoiceNumber $numbers,
        /**
         * Required.
         *
         * A nullable parameter with a default is not auto-resolved: `Container::resolveClass()` returns the
         * default whenever one exists and the class is not explicitly bound, without ever attempting to
         * build it. Optional, every container-resolved issuer would hold null, the determination would never
         * run, and every document would go out without tax, which is what this issuer issued before it
         * consulted the basis, so nothing would look wrong.
         *
         * An optional dependency also says the wrong thing about this class. An issuer that cannot consult
         * the basis cannot decide whether a figure may be stated, and the honest shape of that is a
         * constructor that will not build without one.
         */
        private OrderTaxBasis $basis,
        /** Required for the same reason: a default here would never be resolved. */
        private BuyerPartyResolver $buyers,
        /** Required for the same reason too: with a default, no application's guard would ever be asked. */
        private GuardsInvoices $guard,
    ) {}

    /**
     * Issue the invoice for this order, or return null when it already has one.
     *
     * Never throws into the billing cycle. The money is already collected at this point, and a failure to
     * produce the document must not undo that or stop the run — a missing invoice is recoverable, a cycle
     * that reports failure after taking the money is not. The failure is reported and announced instead, see
     * notIssued(), and calling this again for the order issues the document once the cause is fixed.
     *
     * The document is written in a transaction of its own, which inside the cycle's is a savepoint. On
     * PostgreSQL a failed statement aborts the transaction it runs in, so without one the cycle's next
     * statement failed too; and a number the failed document drew goes back with it, so the series keeps no
     * gap. A deadlock is the one failure passed on: the server has already ended the cycle's whole
     * transaction, and there is nothing left to carry on in.
     */
    public function issue(Order $order): ?InvoiceRecord
    {
        try {
            return $order->getConnection()->transaction(fn (): ?InvoiceRecord => $this->raise($order));
        } catch (DeadlockException $deadlock) {
            throw $deadlock;
        } catch (Throwable $failure) {
            $this->notIssued($order, $failure);

            return null;
        }
    }

    /**
     * Report an order the issuing failed for, and announce it, without letting either throw into the cycle.
     *
     * The failure goes to the application's exception handler, where an operator looks for it, and
     * {@see InvoiceNotIssued} names the order, so a listener can tell whoever keeps the books. A listener that
     * throws is reported too, because its failure must not undo the collection either.
     *
     * The announcement waits for the commit of the transaction the issuing ran in, the outermost one included, and
     * a transaction that rolls back announces nothing. The catch waits with it, so a listener that throws after the
     * commit is reported as well, and the code that committed carries on.
     */
    private function notIssued(Order $order, Throwable $failure): void
    {
        $this->report($failure);

        BillingConnection::connection()->afterCommit(function () use ($order, $failure): void {
            try {
                Container::getInstance()->make(Dispatcher::class)->dispatch(
                    new InvoiceNotIssued($order, $failure->getMessage()),
                );
            } catch (Throwable $unheard) {
                $this->report($unheard);
            }
        });
    }

    private function raise(Order $order): ?InvoiceRecord
    {
        if (InvoiceRecord::model()::query()->where('order_id', $order->getKey())->exists()) {
            return null;
        }

        $issuedAt = Carbon::now();
        // Interest for a delay is compensation as a late fee is, and its document is outside the scope of VAT too.
        $lateFee = $order->isLateFee() || $order->isLateInterest();
        [$tax, $voucher] = $lateFee ? [null, false] : $this->determined($order);
        // What the order supplied, which is what the document states: its lines without the credit that paid part of
        // them, the same lines and gross the tax was determined on.
        $supply = $this->basis->supplyOf($order);

        // Filled in two passes rather than created from one spread literal, and the reason is a type
        // rather than a taste: the model's own property list is what makes a create() literal checkable,
        // and spreading a computed array into it erases that for every key at once. Two fills keep the
        // document's fixed columns under that check while the tax columns stay a computed set — one
        // insert either way, so the unique constraint on `order_id` still decides a concurrent second run.
        $invoice = InvoiceRecord::resolve();

        $invoice->fill([
            'owner_type' => $order->owner_type,
            'owner_id' => $order->owner_id,
            'provider' => $order->provider,
            'order_id' => $order->getKey(),
            'number' => $this->numbers->next($issuedAt),
            'total_minor' => $supply->gross->minorUnits,
            // The net, and only where one was established. Null otherwise, for the same reason `tax_minor`
            // is null there: a subtotal equal to the total is not the absence of a claim, it is the claim
            // that the supply was untaxed. That is right under a small-business regime or an exempt supply
            // and wrong under a taxable one, and nobody determined which — so the document says nothing
            // rather than guessing, exactly as it already does about the tax.
            //
            // The page falls back to `total_minor - (tax_minor ?? 0)` where the column is null, and the
            // e-invoice reads the net from the frozen lines, which carry theirs wherever this column does —
            // see frozenLines(). What stops is the record asserting a number as established when it was
            // assumed.
            //
            // The two tax readers never saw it either: `PeriodicTaxReturn` skips a sale that is not `oss`
            // with a destination country, and `InvoiceCrossBorderSalesCounter` selects on a non-empty
            // `destination_country`. Both columns are part of the basis block, so a document without a
            // basis is outside both — which is why dropping the net here cannot understate a filed return.
            'subtotal_minor' => $lateFee ? $supply->gross->minorUnits : $tax?->net->minorUnits,
            'currency' => $order->currency,
            'status' => InvoiceStatus::Paid,
            'issued_at' => $issuedAt,
            'lines' => $this->frozenLines($supply->lines, $tax, $lateFee),
        ]);

        $invoice->fill($lateFee ? $this->outsideTheScope() : $this->taxAttributes($tax, $voucher));
        $invoice->fill($this->buyerAttributes($invoice, $tax));
        $invoice->save();

        // Asked once the document is whole, language and note included, which the model writes as it is saved. A
        // refusal ends the transaction as any failure does, so the row and its number go back.
        $this->guard->check($invoice);

        return $invoice;
    }

    /**
     * The tax columns of a late fee's document: no tax, because none ever reached the payment.
     *
     * Stated rather than left null, and that is the difference to a document without a basis. Null says nobody
     * determined the tax; here it is determined, and the answer is that the payment is outside the scope of VAT
     * ({@see TaxExemptionReason::NotConsideration}, which carries the sources). The e-invoice renders category O
     * from the reason, with no rate on a line; its breakdown states none in CII and 0 in XRechnung.
     *
     * @return array<string, mixed>
     */
    private function outsideTheScope(): array
    {
        return [
            'tax_minor' => 0,
            'tax_rate_bps' => 0,
            'reverse_charge' => false,
            'tax_exempt' => false,
            'oss' => false,
            'tax_exemption_reason' => TaxExemptionReason::NotConsideration,
        ];
    }

    /**
     * The buyer as the document freezes it, or nothing where there is nothing to say.
     *
     * Two sources, and neither is enough alone. The application knows the customer's name and address and
     * says so through {@see BuyerPartyResolver}. The package knows the tax facts it decided the supply on:
     * the VAT ID a register confirmed and the country that ID registers the buyer in. A reverse-charged
     * invoice without the buyer's ID is not a reverse-charged invoice, so the ID and its country come from
     * the tax facts and win over the resolver's, which may describe the customer record as it stands today.
     *
     * Nothing at all is written when neither source says anything, so a consumer's invoice under the default
     * binding is the document it always was.
     *
     * @return array<string, mixed>
     */
    private function buyerAttributes(InvoiceRecord $invoice, ?DeterminedOrderTax $tax): array
    {
        $snapshot = $this->resolvedParty($invoice)?->toArray() ?? [];

        if ($tax instanceof DeterminedOrderTax && $tax->buyerVatId !== null && $tax->buyerCountry !== null) {
            $snapshot['vat_id'] = $tax->buyerVatId;
            $snapshot['country'] = $tax->buyerCountry;
        }

        return $snapshot === [] ? [] : ['buyer' => $snapshot];
    }

    /**
     * What the application says about this customer, or null where it says nothing or cannot be asked.
     *
     * A resolver that throws is the application's defect, and it must not cost a document for money that
     * already moved: it is reported and the invoice is raised with the tax facts alone.
     */
    private function resolvedParty(InvoiceRecord $invoice): ?Party
    {
        $type = $invoice->getAttribute('owner_type');

        if (! is_string($type) || ! class_exists(Relation::getMorphedModel($type) ?? $type)) {
            return null;
        }

        try {
            $owner = $invoice->owner;

            return $owner instanceof Model ? $this->buyers->partyFor($owner) : null;
        } catch (Throwable $exception) {
            $this->report($exception);

            return null;
        }
    }

    /**
     * Hand a failure to the application's exception handler, where one is bound.
     *
     * Through the contract rather than Foundation's `report()` helper, which exists only inside a full
     * application: this package requires `illuminate/contracts`, not `laravel/framework`.
     */
    private function report(Throwable $failure): void
    {
        $container = Container::getInstance();

        if ($container->bound(ExceptionHandler::class)) {
            $container->make(ExceptionHandler::class)->report($failure);
        }
    }

    /**
     * The tax basis for this cycle, or null where none could be established, and whether the order sold a
     * multi-purpose voucher, which no tax falls on when it is sold.
     *
     * A failure is not caught here. It ends the issuing in issue() before a number is drawn: a refusal leaves the
     * document without tax, but after a failure nobody knows whether a tax was due. See the class docblock.
     *
     * @return array{?DeterminedOrderTax, bool}
     */
    private function determined(Order $order): array
    {
        $tax = $this->basis->for($order);

        return [$tax, ! $tax instanceof DeterminedOrderTax && $this->basis->sellsAMultiPurposeVoucher($order)];
    }

    /**
     * The tax columns a determined cycle freezes, or none at all.
     *
     * An empty array rather than a row of nulls, so a document with no basis is written exactly as it was
     * before this seam existed — the model's own defaults decide those columns, and a null spread over them
     * here would be a second place that says what they are.
     *
     * A document that sold a multi-purpose voucher states no tax either, and freezes the one fact it does
     * establish: what it sold. The DATEV export reads it to book that money as a liability rather than as revenue
     * ({@see OrderTaxBasis::sellsAMultiPurposeVoucher()}).
     *
     * @return array<string, mixed>
     */
    private function taxAttributes(?DeterminedOrderTax $tax, bool $voucher): array
    {
        if (! $tax instanceof DeterminedOrderTax) {
            return $voucher ? ['tax_archetype' => TaxArchetype::Voucher] : [];
        }

        $supply = $tax->characteristics;

        return [
            'tax_minor' => $tax->tax->minorUnits,
            'tax_rate_bps' => $tax->rateBps,
            // The statutory rate beside the charged quotient: the return groups by it and the ledger picks its
            // revenue account by it, and neither may see 19.07 % where the law says 19 %.
            'supply_rate_bps' => $tax->appliedRateBps > 0 ? $tax->appliedRateBps : null,
            'reverse_charge' => $tax->reverseCharge,
            'tax_exempt' => $tax->exempt,
            'oss' => $tax->oneStopShop,
            'tax_archetype' => $supply->archetype,
            'place_of_supply_rule' => $supply->placeOfSupply,
            'tax_rate_category' => $supply->rateCategory,
            'tax_exemption_reason' => $supply->exemptionReason,
            'destination_country' => $supply->destinationCountry,
            'destination_subdivision' => $supply->destinationSubdivision,
            'recipient_tax_status' => $tax->recipient,
            // Both inclusive, and the end is a day earlier than the subscription's own period end — see
            // OrderTaxBasis::periodOf(), which is the one place that conversion is made.
            'service_period_start' => $tax->period->from,
            'service_period_end' => $tax->period->to,
        ];
    }

    /**
     * The lines as they stood, in the order they were billed, each stated the way a document line is read.
     *
     * A discount or a credit line carries a negative total and is kept as such: an invoice that shows the
     * gross and nets the discount away tells the reader a price that was never charged.
     *
     * The order was priced gross, and a document line is read for its net, its net unit price and its rate. So the
     * determined tax is shared out over the lines in proportion to their totals, which makes the line nets add up to
     * the document's net exactly, and each line carries the statutory rate the supply was taxed at. A late fee is
     * outside the scope of the tax, so its lines are their totals at 0%. A document with no basis states neither, as
     * it states no net and no tax above them: {@see Line::fromArray()} then reads a line's total as its amount and
     * says that its net was never stated.
     *
     * The lines are the supply's ({@see OrderSupply}): a credit that paid part of the order is not one of them.
     * It is a payment, and a line of it would carry a net and a rate the document's own net does not.
     *
     * @param  list<OrderItem>  $items
     * @return list<array<string, mixed>>
     */
    private function frozenLines(array $items, ?DeterminedOrderTax $tax, bool $lateFee): array
    {
        $shares = $tax instanceof DeterminedOrderTax ? $this->taxShares($tax->tax, $items) : [];
        $rate = $tax instanceof DeterminedOrderTax ? $this->lineRate($tax) : 0.0;

        $lines = [];

        foreach ($items as $index => $item) {
            $line = [
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price_minor' => $item->unit_price_minor,
                'total_minor' => $item->total_minor,
                'currency' => $item->currency,
                'type' => $item->type->value,
            ];

            if ($lateFee || $tax instanceof DeterminedOrderTax) {
                $net = $item->total_minor - ($shares[$index] ?? 0);

                $line['unit_price_minor'] = $item->quantity !== 0 ? intdiv($net, $item->quantity) : $net;
                $line['net_minor'] = $net;
                $line['tax_rate'] = $rate;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The rate a line states, as a percentage: the statutory rate the supply was taxed at.
     *
     * The quotient of the rounded amounts is no rate a country has, and a line states the law's. Where the
     * calculator named no rate although tax was charged, the quotient to one decimal stands in for it, which is what
     * the lines frozen from Stripe state for the same reason.
     */
    private function lineRate(DeterminedOrderTax $tax): float
    {
        if ($tax->appliedRateBps > 0) {
            return $tax->appliedRateBps / 100;
        }

        return $tax->net->minorUnits > 0 ? round($tax->tax->minorUnits / $tax->net->minorUnits * 100, 1) : 0.0;
    }

    /**
     * The document's tax shared out over its lines in proportion to their totals, adding up to it exactly.
     *
     * Each line takes its proportion rounded down, and the cents that leaves over go one each to the lines that lost
     * the largest fraction, the earlier line first where two lost the same. So a line's share is less than a cent from
     * its proportion, and a line whose proportion is a whole amount takes exactly that. {@see Money::allocate()} hands
     * the leftover to the first entries, whatever they lost, which stated a line a cent off its own net.
     *
     * A discount line takes a negative share, as its total is negative. It is rounded down as well, so what is left
     * over is never negative. Lines that add up to nothing have no proportion to share by, and their order charged
     * no tax to share either.
     *
     * @param  list<OrderItem>  $items
     * @return list<int>
     */
    private function taxShares(Money $tax, array $items): array
    {
        $totals = array_map(static fn (OrderItem $item): int => $item->total_minor, $items);
        $sum = array_sum($totals);

        if ($tax->isZero() || $totals === [] || $sum <= 0) {
            return array_fill(0, count($totals), 0);
        }

        // What rounding down takes off each line, in units of one `$sum`th of a cent. PHP's remainder has the sign of
        // the dividend, so a negative line's is moved up into the same range as the others.
        $lost = array_map(static fn (int $total): int => (($tax->minorUnits * $total) % $sum + $sum) % $sum, $totals);
        $shares = array_map(static fn (int $total, int $rest): int => intdiv($tax->minorUnits * $total - $rest, $sum), $totals, $lost);

        // What all lines lost together is a whole number of cents, and that many lines take one more. The sort is
        // stable, so of two lines that lost the same the earlier one comes first.
        $leftOver = intdiv(array_sum($lost), $sum);
        arsort($lost);
        $toppedUp = array_flip(array_slice(array_keys($lost), 0, $leftOver));

        return array_map(
            static fn (int $share, int $index): int => isset($toppedUp[$index]) ? $share + 1 : $share,
            $shares,
            array_keys($shares),
        );
    }
}
