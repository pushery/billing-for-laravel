<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Illuminate\Database\Eloquent\Model;
use Pushery\Billing\Enums\CreditReason;
use Pushery\Billing\Enums\OrderItemType;
use Pushery\Billing\Models\Order;
use Pushery\Billing\Models\OrderItem;
use Pushery\Billing\ValueObjects\CreditSource;
use Pushery\Billing\ValueObjects\Money;

/**
 * Gives back the credit an order spent, where the order is not collected after all.
 *
 * Credit is spent before the charge, so without this the owner would have lost it on an order that is then refused or
 * closed, and a retry that found the balance empty would charge the full amount. The order's credit line is written in
 * the same transaction as the debit of the balance, so as long as the line is there, nothing has been given back.
 * Giving it back removes the line and puts its amount back on the total, so the order states what was attempted, and a
 * second call finds nothing to return.
 *
 * @internal
 */
final readonly class SpentCredit
{
    public function __construct(private CreditLedger $ledger) {}

    /** Give the credit on the order's line back to the owner. Nothing where the order has no line, or no owner is found. */
    public function giveBack(?Model $owner, Order $order): void
    {
        $line = $order->items()->where('type', OrderItemType::Credit)->first();

        if (! $owner instanceof Model || ! $line instanceof OrderItem) {
            return;
        }

        // A line is written only for a positive spend, so there is no zero amount to guard against.
        $spent = Money::of(abs($line->total_minor), $order->currency);

        BillingConnection::connection()->transaction(function () use ($owner, $order, $spent): void {
            $this->ledger->credit($owner, $spent, CreditReason::ChargeOffsetReturned, CreditSource::for($order));

            $order->items()->where('type', OrderItemType::Credit)->delete();
            $order->update(['total_minor' => $order->total_minor + $spent->minorUnits]);
        });
    }
}
