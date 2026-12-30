<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Pushery\Billing\Dunning\DefaultInterest;
use Pushery\Billing\Enums\OrderStatus;
use Pushery\Billing\Models\Order;
use Pushery\Billing\Models\Subscription;

/**
 * Which orders `cancelNow()` ended with nothing more owed.
 *
 * The one place that decides it. An order is waived where it belongs to a subscription whose `waived_at` is not earlier
 * than the order's `created_at`. The column stays when a new subscription takes the row over, because that one's orders
 * are written after it.
 *
 * A cycle and the rest of a period name their subscription. A chargeback collected again and a late fee name it in their
 * reference, and default interest and its lump sum name the cycle that was paid late. A charge on the mandate belongs to
 * no subscription, so it is never waived.
 *
 * @internal
 */
final class WaivedOrders
{
    /** The prefix of the reference a late fee carries, followed by its subscription, as the dunning advance writes it. */
    private const string LATE_FEE = 'dunning:';

    /** Whether the order was written before the subscription was ended with nothing more owed. */
    public static function covers(Subscription $subscription, Order $order): bool
    {
        return $subscription->waived_at instanceof CarbonInterface
            && $order->created_at instanceof CarbonInterface
            && $order->created_at->lessThanOrEqualTo($subscription->waived_at);
    }

    /** The subscription whose end waived the order, or null where none did. */
    public static function waiverOf(Order $order): ?Subscription
    {
        $subscription = self::subscriptionOf($order);

        return $subscription instanceof Subscription && self::covers($subscription, $order) ? $subscription : null;
    }

    /**
     * The open charges of their own that belong to the subscription, locked until the transaction ends.
     *
     * @return Collection<int, Order>
     */
    public static function openChargesOf(Subscription $subscription): Collection
    {
        return Order::model()::query()
            ->where('owner_type', $subscription->owner_type)
            ->where('owner_id', $subscription->owner_id)
            ->where('status', OrderStatus::Open)
            ->lockForUpdate()
            ->get()
            ->filter(static fn (Order $order): bool => self::subscriptionOf($order)?->is($subscription) === true)
            ->values();
    }

    /** The subscription an order belongs to, or null where it belongs to none or that one is gone. */
    private static function subscriptionOf(Order $order): ?Subscription
    {
        $reference = (string) $order->reference;
        $key = $order->subscription_id;

        foreach ([Order::CHARGEBACK, self::LATE_FEE] as $prefix) {
            if (str_starts_with($reference, $prefix)) {
                $key = strstr(substr($reference, strlen($prefix)), ':', true);
            }
        }

        foreach ([DefaultInterest::REFERENCE, DefaultInterest::LUMP_SUM_REFERENCE] as $prefix) {
            if (str_starts_with($reference, $prefix)) {
                $key = Order::model()::query()->find(substr($reference, strlen($prefix)))?->subscription_id;
            }
        }

        return $key === null || $key === false ? null : Subscription::model()::query()->find($key);
    }
}
