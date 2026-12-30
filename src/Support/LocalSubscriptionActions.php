<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Pushery\Billing\Contracts\AppliesScheduledSwaps;
use Pushery\Billing\Contracts\CanTransactMoney;
use Pushery\Billing\Contracts\EndsNowOnTheOwnersRequest;
use Pushery\Billing\Contracts\PausesSubscriptions;
use Pushery\Billing\Contracts\PlanCatalog;
use Pushery\Billing\Contracts\ProrationStrategy;
use Pushery\Billing\Contracts\SubscriptionActions;
use Pushery\Billing\Drivers\NullSubscriptionActions;
use Pushery\Billing\Enums\BillingInterval;
use Pushery\Billing\Enums\OrderStatus;
use Pushery\Billing\Enums\SubscriptionState;
use Pushery\Billing\Enums\SwapTiming;
use Pushery\Billing\Events\SubscriptionPaused;
use Pushery\Billing\Events\SubscriptionUnpaused;
use Pushery\Billing\Exceptions\EligibilityDenied;
use Pushery\Billing\Exceptions\EndInsidePeriodIsFinal;
use Pushery\Billing\Exceptions\SwapRefusedWhilePaused;
use Pushery\Billing\Models\Subscription;
use Pushery\Billing\ValueObjects\CancellationSurvey;
use Pushery\Billing\ValueObjects\MerchantScope;
use Pushery\Billing\ValueObjects\Plan;

/**
 * Cancel, resume and swap for a driver whose subscription state lives here rather than at a provider.
 *
 * Stripe's adapter tells Stripe and lets the webhook come back. A local engine is the record — there is
 * nobody to tell — so these operate on the row directly. Without this the local drivers fell back to
 * {@see NullSubscriptionActions}, whose methods are empty: canceling did
 * nothing, swapping did nothing, and neither said so. A screen that reports success and changes nothing
 * is the worst of the three possible failures.
 *
 * ## Upgrade now, downgrade at the period end
 *
 * An upgrade takes effect immediately and books the proration credit for the unused remainder of the old
 * plan — the customer asked for more and is charged the difference. A downgrade is scheduled for the
 * period end by default, because they have already paid for the period they are in: switching them down
 * at once would take away access they bought. `billing.subscriptions.downgrade_timing` flips that for an
 * install that would rather refund than wait, and both screens read the same value so they cannot
 * disagree about when a change lands.
 *
 * ## Why a swap is gated and a cancellation is not
 *
 * Swapping reprices and books a proration — a money movement — so it is refused for an ineligible owner
 * even when a caller bypassed the UI. Cancel, resume and cancelNow move no money and stay ungated, which
 * is deliberate: account deletion must always be able to cancel, and an eligibility failure that blocked
 * it would trap a customer in a subscription they are trying to leave. `endNow()` stays ungated for the
 * same reason: it moves no money either, it only brings the last cycle forward, and the run collects that
 * cycle like any other.
 */
final readonly class LocalSubscriptionActions implements AppliesScheduledSwaps, EndsNowOnTheOwnersRequest, PausesSubscriptions, SubscriptionActions
{
    public function __construct(
        private PlanCatalog $plans,
        private ProrationStrategy $proration,
        private CanTransactMoney $eligibility,
        private PlanSwapPlanner $planner,
    ) {}

    /**
     * End the subscription at the end of the period it is in, rather than at once.
     *
     * The row stays `active` until then — `ends_at` is what marks the grace period, and the state reads
     * from it. Canceling is not the same as losing access, and a customer who cancels on day two of a
     * month keeps the month.
     *
     * The schedule stays where it is. The engine collects a period at its end, so the cycle due then is the
     * one that bills this period, and the end makes it the last: it closes the subscription instead of
     * opening the next period. Clearing the schedule here meant the period was never billed and the row
     * never ended.
     *
     * A subscription already canceled to a moment inside its period keeps that moment. Moving it out to
     * the period end would give back time a prorated cancellation may have refunded.
     */
    public function cancel(Model $billable, ?CancellationSurvey $survey = null, ?MerchantScope $merchant = null, ?string $type = null): void
    {
        $subscription = $this->subscriptionFor($billable, $merchant, $type);

        if (! $subscription instanceof Subscription || $subscription->endInsideItsPeriod() instanceof Carbon) {
            return;
        }

        // A paused subscription is collected by no run, so an end at the period end would never be reached. It
        // ends now, with nothing more billed: the customer has no access while it rests.
        if ($subscription->paused()) {
            $this->endWithoutBilling($subscription);

            return;
        }

        $subscription->update(['ends_at' => $subscription->current_period_end]);
    }

    /**
     * Take back a cancellation that has not landed yet.
     *
     * Only meaningful while the subscription is still inside the period it was canceled in; once it has
     * ended there is nothing to resume, and pretending otherwise would silently restore a subscription
     * nobody is paying for.
     *
     * A cancellation to a moment inside the period is refused rather than taken back. It is final on every
     * driver, because on a driver that collects in advance the rest of the period may have been refunded,
     * and one rule for all of them is the one a screen can rely on.
     *
     * A planned run stays where it is, a retry of the dunning or an announced debit included. An empty schedule
     * gets the period end, except in arrears, where it means that no attempt is left.
     *
     * @throws InvalidArgumentException when the subscription was canceled to a moment inside its period
     */
    public function resume(Model $billable, ?MerchantScope $merchant = null, ?string $type = null): void
    {
        $subscription = $this->subscriptionFor($billable, $merchant, $type);

        if (! $subscription instanceof Subscription || ! $subscription->onGracePeriod()) {
            return;
        }

        $early = $subscription->endInsideItsPeriod();

        if ($early instanceof Carbon) {
            throw EndInsidePeriodIsFinal::forResume($early);
        }

        $changes = ['ends_at' => null];

        // Left out of the write where a run is planned, so one that plans anew at the same time keeps its date.
        if ($subscription->scheduled_processing_at === null && ! $subscription->pastDue()) {
            $changes['scheduled_processing_at'] = $subscription->current_period_end;
        }

        $subscription->update($changes);
    }

    /**
     * End the subscription at a moment inside the period it is in.
     *
     * The same shape as `cancel()` with an earlier date: the row stays `active` until then and `ends_at`
     * marks the grace period. A run planned later, or none, moves to that moment, where it bills the days up
     * to it and closes the subscription. An earlier run keeps its date, an announced debit for one, and in
     * arrears the schedule stays as the dunning left it.
     *
     * @throws InvalidArgumentException when the moment has passed or lies after the period end
     */
    public function cancelAt(Model $billable, CarbonInterface $endsAt, ?MerchantScope $merchant = null, ?string $type = null): void
    {
        $subscription = $this->subscriptionFor($billable, $merchant, $type);

        if (! $subscription instanceof Subscription) {
            return;
        }

        $subscription->assertCanEndAt($endsAt);

        // Paused, no run would reach the date: the subscription ends now, as a cancellation at the period end does.
        if ($subscription->paused()) {
            $this->endWithoutBilling($subscription);

            return;
        }

        $changes = ['ends_at' => CarbonImmutable::instance($endsAt)];
        $planned = $subscription->scheduled_processing_at;

        // Left out of the write where the schedule stays, so a run that plans anew at the same time keeps its date.
        if (! $subscription->pastDue() && ($planned === null || $planned->greaterThan($endsAt))) {
            $changes['scheduled_processing_at'] = CarbonImmutable::instance($endsAt);
        }

        $subscription->update($changes);
    }

    /**
     * Let the subscription rest: no run collects it and it grants no access until it is taken up again.
     *
     * Nothing is asked of a provider, because the engine that would collect it is this package's own. The moment is
     * recorded, so the time the pause takes can be added to the period when it goes on.
     *
     * @throws InvalidArgumentException when the subscription is not active, or is ending
     */
    public function pause(Model $billable, ?MerchantScope $merchant = null, ?string $type = null): void
    {
        $subscription = $this->subscriptionFor($billable, $merchant, $type);

        if (! $subscription instanceof Subscription) {
            return;
        }

        if (! $subscription->active() || $subscription->ends_at !== null) {
            throw new InvalidArgumentException(
                "Cannot pause the subscription ({$subscription->status}): only an active subscription that is not ending can rest."
            );
        }

        $subscription->update(['status' => SubscriptionState::Paused->value, 'paused_at' => CarbonImmutable::now()]);

        Event::dispatch(new SubscriptionPaused($billable));
    }

    /**
     * Take the paused subscription up again, from now, with the time it rested added to the period it is in.
     *
     * Collected in advance, the period was paid before the pause, so the paid days that were left when it began are
     * there after it. Collected in arrears, the bill that closes the period prices the days the customer had, not the
     * days it rested. The next run is moved by the same time, and so is a plan change scheduled for the period end.
     */
    public function unpause(Model $billable, ?MerchantScope $merchant = null, ?string $type = null): void
    {
        $subscription = $this->subscriptionFor($billable, $merchant, $type);
        $pausedAt = $subscription?->paused_at;

        if (! $subscription instanceof Subscription || ! $subscription->paused() || ! $pausedAt instanceof Carbon) {
            return;
        }

        $seconds = max(0, CarbonImmutable::now()->getTimestamp() - $pausedAt->getTimestamp());
        $swapAt = $subscription->scheduled_swap_at;

        $subscription->update([
            'status' => SubscriptionState::Active->value,
            'paused_at' => null,
            'current_period_end' => $subscription->current_period_end?->copy()->addSeconds($seconds),
            'scheduled_processing_at' => $subscription->scheduled_processing_at?->copy()->addSeconds($seconds),
            // A change scheduled for the period end moves with it. One whose moment came before the pause began
            // belongs to a period the pause did not reach, and keeps that moment.
            'scheduled_swap_at' => $swapAt instanceof Carbon && $swapAt->greaterThan($pausedAt) ? $swapAt->copy()->addSeconds($seconds) : $swapAt,
        ]);

        Event::dispatch(new SubscriptionUnpaused($billable, $seconds));
    }

    /**
     * End it now and bill nothing more, not even the days of the period in progress.
     *
     * This engine bills a period at its end, so those days have not been paid, and ending here gives them up.
     * That is what account deletion, a withdrawal and a reversed sale need, and they take this path. It is
     * deliberately ungated, because account deletion must not be able to fail. An owner who asks to leave is
     * ended through {@see self::endNow()} instead, which bills the days they had.
     *
     * What the subscription had written by now is not collected either. `waived_at` records the moment
     * ({@see WaivedOrders}), its open charges of their own close as failed, and its arrears end with it. Credit such a
     * charge had spent goes back to the balance.
     */
    public function cancelNow(Model $billable, ?MerchantScope $merchant = null, ?string $type = null): void
    {
        // Run again after a deadlock, where this transaction is the outermost one, the only one the framework runs again:
        // the orders are locked here before the balance, and after it where the engine closes an order. The row is read
        // inside the transaction and under a lock, because a model saved in an attempt that was rolled back still takes
        // its values for stored, so a second attempt with it would write nothing.
        BillingConnection::connection()->transaction(function () use ($billable, $merchant, $type): void {
            $subscription = $this->subscriptionFor($billable, $merchant, $type, lock: true);

            if (! $subscription instanceof Subscription) {
                return;
            }

            $this->endWithoutBilling($subscription);

            // The arrears go too, so no further attempt, reminder or late fee follows from them.
            $subscription->update([
                'waived_at' => CarbonImmutable::now(),
                'delinquent_since' => null,
                'dunning_level' => 0,
                'payment_reminded_on' => null,
            ]);

            $spentCredit = Container::getInstance()->make(SpentCredit::class);

            foreach (WaivedOrders::openChargesOf($subscription) as $charge) {
                $spentCredit->giveBack($billable, $charge);
                $charge->update(['status' => OrderStatus::Failed, 'processed_at' => Carbon::now()]);
            }
        }, LockedRow::ATTEMPTS);
    }

    /**
     * End it now because the owner asked, and bill the days of the period in progress they have already had.
     *
     * Those days were provided and nothing has been paid for them yet, so they are owed, and ending the row the
     * way {@see self::cancelNow()} does would leave them unbilled. It ends the way a cancellation as of now does, but
     * the last cycle is due now, also for a subscription in arrears whose schedule {@see self::cancelAt()} leaves as
     * it is: the next run bills the days up to it and closes the subscription. Until that run the row stays what it
     * was, as it does after any `cancelAt()`, so it cannot be replaced by a new subscription while its last cycle is
     * still open.
     *
     * A period that has already ended is billed in full, because every day of it was provided. Its collection is
     * due or being retried, so the row ends at that period end and keeps its schedule. A row that does not know
     * its period, or is in a state no run collects, has nothing that could be billed and ends at once. Unlike
     * {@see self::cancelNow()}, this waives nothing: what the subscription already owes stays owed.
     */
    public function endNow(Model $billable, ?MerchantScope $merchant = null, ?string $type = null): void
    {
        $subscription = $this->subscriptionFor($billable, $merchant, $type);

        if (! $subscription instanceof Subscription) {
            return;
        }

        $periodEnd = $subscription->current_period_end;

        if ($periodEnd === null || ! in_array($subscription->status, Subscription::COLLECTED_STATES, true)) {
            $this->endWithoutBilling($subscription);

            return;
        }

        $now = CarbonImmutable::now();

        if ($periodEnd->lessThanOrEqualTo($now)) {
            $subscription->update([
                'ends_at' => CarbonImmutable::instance($periodEnd),
                'scheduled_tier_key' => null,
                'scheduled_swap_at' => null,
            ]);

            return;
        }

        $subscription->update([
            'ends_at' => $now,
            'scheduled_processing_at' => $now,
            'scheduled_tier_key' => null,
            'scheduled_swap_at' => null,
        ]);
    }

    /** End the row at once with nothing left on the schedule, so no run bills it again. */
    private function endWithoutBilling(Subscription $subscription): void
    {
        $subscription->update([
            'status' => SubscriptionState::Ended->value,
            'ends_at' => CarbonImmutable::now(),
            'scheduled_processing_at' => null,
            'scheduled_tier_key' => null,
            'scheduled_swap_at' => null,
        ]);
    }

    /**
     * Move the contract to another tier: now for an upgrade, at the period end for a downgrade.
     *
     * A contract of a type other than the default is swapped without proration or not at all. The proration
     * strategy prices the owner, not a row: it reads the tier and the period the owner resolves to, which
     * are the default contract's. Prorating a sponsorship against them would credit the unused remainder of
     * a different contract, so that combination is refused before anything changes.
     */
    public function swap(Model $billable, string $tierKey, bool $prorate = true, ?MerchantScope $merchant = null, ?string $type = null, ?BillingInterval $interval = null): void
    {
        if (! $this->eligibility->check($billable)) {
            throw EligibilityDenied::forMoneyMovement();
        }

        // The local engine bills a tier at its default interval; it keeps no interval on the subscription to bill another.
        if ($interval instanceof BillingInterval && $interval !== $this->plans->planFor($tierKey)?->interval) {
            throw new InvalidArgumentException("The local billing engine bills tier '{$tierKey}' at its default interval, not at {$interval->value}.");
        }

        $this->reprice($billable, $tierKey, $prorate, $merchant, $type);
    }

    /** The swap a scheduled change comes to, without asking the gate again: it was asked when the change was made. */
    public function applyScheduledSwap(Model $billable, string $tierKey, bool $prorate = true, ?MerchantScope $merchant = null, ?string $type = null, ?BillingInterval $interval = null): void
    {
        if ($interval instanceof BillingInterval && $interval !== $this->plans->planFor($tierKey)?->interval) {
            throw new InvalidArgumentException("The local billing engine bills tier '{$tierKey}' at its default interval, not at {$interval->value}.");
        }

        $this->reprice($billable, $tierKey, $prorate, $merchant, $type);
    }

    private function reprice(Model $billable, string $tierKey, bool $prorate, ?MerchantScope $merchant, ?string $type): void
    {
        $plan = $this->plans->planFor($tierKey);

        if (! $plan instanceof Plan) {
            throw new InvalidArgumentException("Tier '{$tierKey}' is not in the catalog.");
        }

        $subscription = $this->subscriptionFor($billable, $merchant, $type);

        if (! $subscription instanceof Subscription) {
            throw new InvalidArgumentException('Cannot swap: the billable has no subscription.');
        }

        // No run collects a paused subscription, and a swap prorates against a period end the pause has not moved
        // yet. So the change waits for it to go on: refused when a person asks, and kept by the runner when it is due.
        if ($subscription->paused()) {
            throw SwapRefusedWhilePaused::forSwap();
        }

        if ($prorate && ($type ?? Subscription::TYPE_DEFAULT) !== Subscription::TYPE_DEFAULT) {
            throw new InvalidArgumentException(
                "Cannot prorate a swap of the [{$type}] contract: the local engine prices proration against the "
                .'default contract. Swap it with prorate: false.'
            );
        }

        $due = $this->isDueSchedule($subscription, $tierKey);

        if (! $due && $this->landsAtPeriodEnd($subscription, $tierKey)) {
            $subscription->scheduleSwap($tierKey, $subscription->current_period_end ?? CarbonImmutable::now());

            return;
        }

        // Proration first, then the tier: the strategy reads the plan the subscriber is leaving to work
        // out what the swap is worth, so repricing the row first would price it against the plan they are
        // moving to.
        if ($prorate && $due) {
            $this->carryTheTierBeingLeft($subscription, $plan);
        } elseif ($prorate) {
            $this->proration->applySwap($billable, $plan);
        }

        $subscription->update(['tier_key' => $tierKey]);
        $subscription->cancelScheduledSwap();
    }

    /**
     * Carry the tier a due schedule leaves into the bill of the period it leaves, up to the moment it was scheduled for.
     *
     * A scheduled swap takes effect at its own moment, not when the run gets to it. That moment is where the period
     * it was deferred to begins, and when the run has already opened that period the tier being left held none of
     * its days, so nothing is carried. When the period before is still open, because its collection failed and is
     * being retried, that period ran on the tier being left from its first day to its last, and the retry has to
     * bill it at that tier and not at the one that follows.
     */
    private function carryTheTierBeingLeft(Subscription $subscription, Plan $plan): void
    {
        $current = $subscription->tier_key === null ? null : PeriodPlan::of($this->plans, $subscription, $subscription->tier_key);

        if ($current instanceof Plan && $subscription->scheduled_swap_at !== null) {
            $moved = PeriodPlan::movedTo($this->plans, $subscription, $plan);

            $subscription->accrueTierChange(
                PeriodPlan::scaled($current->amount, $current->interval, $subscription),
                PeriodPlan::scaled($moved->amount, $moved->interval, $subscription),
                $subscription->scheduled_swap_at,
            );
        }
    }

    /**
     * Whether this swap is the row's own schedule coming due: the tier it scheduled, at or after its moment.
     *
     * The scheduled-swap runner applies a due downgrade through this same method. Without this answer the
     * downgrade was a downgrade again, so it was scheduled again for the end of the period that had just
     * begun, and the runner then cleared that schedule too: the tier never moved, and the audit ledger said
     * it had.
     */
    private function isDueSchedule(Subscription $subscription, string $tierKey): bool
    {
        return $subscription->scheduled_tier_key === $tierKey
            && $subscription->scheduled_swap_at !== null
            && ! $subscription->scheduled_swap_at->isFuture();
    }

    /**
     * Whether this change waits for the period end.
     *
     * Only a downgrade waits, and only while the install says so. An upgrade never does — somebody asking
     * for more capacity wants it now, and making them wait for the period end is the one answer nobody
     * asked for.
     *
     * Asked of {@see PlanSwapPlanner}, the reading the account hub prices the swap by. Comparing the prices of the
     * two tiers here while the planner reads their rank would make a tier ranked higher and priced lower an
     * immediate upgrade on the screen, credited there at once, and a downgrade here, scheduled for the period end.
     */
    private function landsAtPeriodEnd(Subscription $subscription, string $tierKey): bool
    {
        return $subscription->tier_key !== null && $this->planner->timingFor($subscription->tier_key, $tierKey) === SwapTiming::PeriodEnd;
    }

    private function subscriptionFor(Model $billable, ?MerchantScope $merchant, ?string $type = null, bool $lock = false): ?Subscription
    {
        $query = Subscription::model()::query()
            ->forOwner($billable)
            ->ofType($type)
            ->forMerchant($merchant)
            ->latest('id');

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }
}
