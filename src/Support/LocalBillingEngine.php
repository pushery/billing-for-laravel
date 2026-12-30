<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Pushery\Billing\Consumer\AnnualTerms;
use Pushery\Billing\Consumer\CustomerTypes;
use Pushery\Billing\Contracts\BillingEngine;
use Pushery\Billing\Contracts\ChargesOnTheMandate;
use Pushery\Billing\Contracts\CollectsDirectDebits;
use Pushery\Billing\Contracts\PaymentRails;
use Pushery\Billing\DirectDebit\PreNotifications;
use Pushery\Billing\Discounts\CycleCouponApplier;
use Pushery\Billing\Discounts\DiscountAllowances;
use Pushery\Billing\Dunning\ConfigDunningLadder;
use Pushery\Billing\Dunning\DefaultInterest;
use Pushery\Billing\Enums\AuditSource;
use Pushery\Billing\Enums\BillingInterval;
use Pushery\Billing\Enums\CollectionTiming;
use Pushery\Billing\Enums\CreditReason;
use Pushery\Billing\Enums\CustomerType;
use Pushery\Billing\Enums\FallbackAttempt;
use Pushery\Billing\Enums\OrderItemType;
use Pushery\Billing\Enums\OrderStatus;
use Pushery\Billing\Enums\SubscriptionState;
use Pushery\Billing\Enums\TaxArchetype;
use Pushery\Billing\Events\ChargeLeftOpen;
use Pushery\Billing\Events\ChargeOnTheMandatePaid;
use Pushery\Billing\Events\FallbackPaymentMethodCharged;
use Pushery\Billing\Events\PaymentFailed;
use Pushery\Billing\Events\PaymentSucceeded;
use Pushery\Billing\Events\PeriodPaidTwice;
use Pushery\Billing\Invoicing\BooksZone;
use Pushery\Billing\Invoicing\OrderInvoiceIssuer;
use Pushery\Billing\Invoicing\OrderTaxBasis;
use Pushery\Billing\Invoicing\ProratedTermRefund;
use Pushery\Billing\Invoicing\ProrationCreditCorrectionIssuer;
use Pushery\Billing\Jobs\RefundSecondPayment;
use Pushery\Billing\Models\CreditLedgerEntry;
use Pushery\Billing\Models\DirectDebitNotice;
use Pushery\Billing\Models\Order;
use Pushery\Billing\Models\OrderItem;
use Pushery\Billing\Models\PaymentMandate;
use Pushery\Billing\Models\Subscription;
use Pushery\Billing\PriceChanges\PriceChanges;
use Pushery\Billing\ValueObjects\ChargeNarrative;
use Pushery\Billing\ValueObjects\ChargeResult;
use Pushery\Billing\ValueObjects\CreditSource;
use Pushery\Billing\ValueObjects\DriverCapabilities;
use Pushery\Billing\ValueObjects\MandateCharge;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\OrderItemDraft;
use Pushery\Billing\ValueObjects\UpcomingInvoicePreview;
use Throwable;

/**
 * The billing cycle for a driver whose provider does not run one.
 *
 * Stripe is told when to charge and charges itself, so its engine's `tick()` is a deliberate no-op. This
 * one decides on its own initiative, which changes what can go wrong — and the three things that can are
 * what most of this class is about:
 *
 * **The same cycle assembled twice.** A scheduler that overlaps, a retried queue job, an operator running
 * the command by hand: all ordinary, all a second debit if the cycle is not claimed exactly once. The claim
 * is the unique `(subscription_id, period_start)` on the orders table — a database constraint rather than a
 * check, because a check has a window and a constraint does not.
 *
 * **A charge inside a transaction.** The charge is a network call to a provider, and a call held inside an
 * open transaction keeps a row lock for as long as the provider takes to answer — which, on the bad day
 * this matters, is a timeout. So the order is committed first, the charge happens outside, and the result
 * is written afterwards. The cost is a visible intermediate state (an order that is `processing` while the
 * provider decides), which is the honest description of what is actually happening.
 *
 * **One subscriber taking down the run.** A loop that stops at the first exception bills whoever sorts
 * first and silently skips everybody after them, with the failure in the logs rather than in anyone's
 * inbox. Each subscription is therefore isolated, and a failure moves to the next.
 *
 * **How the next driver gets this cycle — the extension point, and it is not inheritance.**
 *
 * Construct it. `new LocalBillingEngine('acme', $acmeRails, $credit, $config)` is the whole of what a
 * second driver does; there is no method to implement and no hook to fill. Everything provider-shaped —
 * how to charge, what a mandate is, what a result means — already crosses the `PaymentRails` seam, so a
 * driver supplies rails and a name and inherits the cycle by using it.
 *
 * This engine is not an abstract base class the second driver extends. An abstract class earns its keep
 * when subclasses must supply something, and here they must not: it would have no abstract member, which is
 * a base class in name only. It would also cost something real — a subclass can override any step, so "the
 * second driver runs what Mollie runs" quietly degrades into "it runs something similar", which is the
 * outcome the shared core exists to prevent. The provider-specific parts are injected collaborators instead.
 *
 * The full cycle, the dunning half included, runs for a provider this package does not ship, and
 * no provider name appears in the code here, because that is how a shared core stops being shared: one
 * reasonable `if` at a time.
 *
 * **When a period is collected** is recorded on each subscription ({@see CollectionTiming}). In advance, the
 * run charges a period when it begins and opens the next one when it ends; in arrears, it charges a period
 * when it closes and opens the next one with the same payment. Everything else here, the claim, the charge
 * outside the transaction, the credit, the dunning, is the same for both.
 *
 * The cycle is assembled as drafts and only then written, which is what lets anything sit between deciding
 * a line and persisting it. The order's total is the sum of its lines rather than a number carried
 * alongside them, so a step that adds a line cannot leave a total that disagrees with what it totals.
 *
 * Two things are still deliberately not here, each its own piece of work rather than an omission: coupon
 * lines, and the local invoice raised from a paid order. Both hook onto the order and its items, which
 * this assembles — so they are additions to what it produces rather than changes to how it collects.
 */
final readonly class LocalBillingEngine implements BillingEngine, ChargesOnTheMandate
{
    /** What a collected cycle resets: the dunning level, the clock the dunning run escalates by, and the last reminder's day. */
    private const array ARREARS_CLEARED = ['dunning_level' => 0, 'delinquent_since' => null, 'payment_reminded_on' => null];

    /**
     * The lines of an order this engine charges on its own rather than as a cycle: a late fee, the rest of a period
     * charged for a change inside it, and what a payer took back from a period that is over. A charge on the mandate is
     * known by its reference instead ({@see self::ofTheirOwn()}).
     */
    private const array CHARGES_OF_THEIR_OWN = [OrderItemType::LateFee, OrderItemType::LateInterest, OrderItemType::Proration, OrderItemType::Chargeback];

    /** The columns of a subscription a cycle is priced and dated from, and the run that collects it. */
    private const array PRICED_FROM = [
        'status', 'tier_key', 'billing_interval', 'current_period_start', 'current_period_end', 'ends_at',
        'seat_quantity', 'seat_quantity_since', 'seat_days_accrued', 'tier_adjustment_accrued',
        'started_at', 'trial_ends_at', 'monthly_terms_at', 'customer_type', 'scheduled_tier_key', 'scheduled_swap_at',
        'scheduled_processing_at',
    ];

    public function __construct(
        private string $provider,
        private PaymentRails $rails,
        private CreditLedger $credit,
        /**
         * Injected rather than reached for through the global `config()`.
         *
         * That helper lives in laravel/framework's Foundation, which this package deliberately does not
         * depend on — it requires focused `illuminate/*` components instead, and an install without
         * Foundation would fatal on the call rather than degrade.
         */
        private Repository $config,
        /**
         * Optional, and null means the chain is not there.
         *
         * A second driver constructs this engine directly — that is the whole of what adopting the cycle
         * costs — so a required parameter here would be a breaking change to the one seam this class
         * exists to keep cheap. An install that configures no steps behaves exactly as it did before the
         * chain existed.
         */
        private ?OrderItemPreprocessorChain $preprocessors = null,
        /**
         * Optional for the same reason as the chain, and null keeps the previous behavior exactly: the
         * cycle is priced from the tier and the subscription's own lines are not consulted.
         */
        private ?CycleItemPricer $pricer = null,
        /** Optional for the same reason; null means a redeemed coupon does not reach the cycle. */
        private ?CycleCouponApplier $coupons = null,
        /** Optional for the same reason; null means a local cycle raises no invoice of its own. */
        private ?OrderInvoiceIssuer $invoices = null,
        /**
         * Optional; null means a failed cycle is not retried on a ladder and stays past_due.
         *
         * That was the behavior before this parameter existed, and it was not a policy — it was an
         * oversight nobody could see: the order stayed `failed`, the claim refused to reopen it, and the
         * money was never collected again.
         */
        private ?ConfigDunningLadder $ladder = null,
        /**
         * The driver's capabilities, so a mandate whose method cannot be charged off-session is refused.
         *
         * Optional and null means no check, which is what every existing caller gets. The capability was
         * declared by both shipped drivers and read by nothing — a value that describes the system and
         * changes none of its behavior is indistinguishable from one that is wrong.
         */
        private ?DriverCapabilities $capabilities = null,
        /**
         * Raises the § 17 correction a redeemed proration credit owes the invoice it came out of.
         *
         * Optional for the same reason as everything above it — a required parameter here would break the
         * one seam this class exists to keep cheap — and the container supplies it, so every ordinary
         * install has it. What null means is stated rather than hidden: a driver that constructs this
         * engine by hand and passes none still offsets balances and raises no corrections for them, and
         * the unbooked share is then reported by the period batch instead. That is the same answer this
         * package gave before the correction existed, not a quiet regression.
         */
        private ?ProrationCreditCorrectionIssuer $prorationCorrections = null,
        /**
         * Records a plan change the cycle applies itself: a change scheduled to the end of a period collected in
         * advance, which the next period has to be charged at. Optional for the same reason as everything above;
         * null applies the change and records nothing beside it.
         */
        private ?BillingEventLog $events = null,
        /**
         * Announces a SEPA direct debit before it is drawn, the agreed number of days ahead. Optional for the same
         * reason as everything above; null draws a debit when it is due and announces nothing, which is what the
         * engine did before the notices existed.
         */
        private ?PreNotifications $notices = null,
        /**
         * Takes the owner's discount allowances off a cycle, after its coupon and before tax. Optional for the same
         * reason as everything above; null bills the cycle as though no allowance had been granted.
         */
        private ?DiscountAllowances $allowances = null,
        /**
         * The declared price changes, which bill a subscription the new price of its tier from the day its announcement
         * named. Optional for the same reason as everything above; null bills every cycle at the tier's own price.
         */
        private ?PriceChanges $priceChanges = null,
        /** Optional for the same reason; null means a cycle paid late owes no default interest. */
        private ?DefaultInterest $interest = null,
        /**
         * Decides the rate a cycle is taxed at while it is priced, for a coupon or an allowance meant before tax. Optional
         * for the same reason as everything above; null prices such a discount as though the cycle carried no tax.
         */
        private ?OrderTaxBasis $taxBasis = null,
        /**
         * Names every line the engine writes itself after the catalog, in the language of its document. Optional for
         * the same reason as everything above; null writes the keys and the English texts.
         */
        private ?LineDescriptions $descriptions = null,
    ) {}

    public function tick(?DateTimeInterface $now = null): void
    {
        $moment = $now instanceof DateTimeInterface ? Carbon::instance($now) : Carbon::now();

        // A ladder that ran out is due again where a new default mandate can pay it, so the run below collects it.
        $this->rearmExhaustedLadders($moment);

        // `lazyById()` rather than `get()`: the run is a scheduled sweep over the whole table, and holding
        // every due subscription in memory is the shape that works in development and dies on the install
        // that most needs it to work. Nor `cursor()`, which PDO buffers whole on MySQL and PostgreSQL, and
        // which keeps its statement open while the cycle below writes and rolls back. Each page here is read
        // completely before any subscription on it is processed.
        $due = Subscription::model()::query()
            ->where('provider', $this->provider)
            ->dueForProcessing($moment)
            ->lazyById();

        foreach ($due as $listed) {
            try {
                // Read again just before it is processed: the page was listed before the charges ahead of this one,
                // and meanwhile the subscription may have ended, with `cancelNow()` for one, and is then left alone.
                $subscription = Subscription::model()::query()
                    ->where('provider', $this->provider)
                    ->dueForProcessing($moment)
                    ->whereKey($listed->getKey())
                    ->first();

                if ($subscription instanceof Subscription) {
                    $this->processCycle($subscription, $moment);
                }
            } catch (Throwable $failure) {
                // Logged and skipped, never rethrown. The alternative is a run that stops here, and the
                // subscribers after this one are then not billed at all — silently, because the exception
                // reads as "the command failed" rather than as "nineteen people were not charged".
                Log::error('billing: a due cycle could not be processed', [
                    'subscription' => $listed->getKey(),
                    'provider' => $this->provider,
                    'reason' => $failure->getMessage(),
                ]);
            }
        }

        $this->endLapsedCancellations($moment);
        $this->announceUpcomingDirectDebits($moment);
        $this->collectAnnouncedCharges($moment);
        $this->retryOpenCharges($moment);
    }

    /**
     * Plan one more attempt for a past-due cycle whose ladder ran out, once its owner has a new way to pay.
     *
     * With no rung left the dunning plans nothing ({@see self::nextAttemptAfter()}), and in a single-seller install nothing
     * else acts on the subscription. A default mandate that changed after the last attempt, one the customer added or
     * chose, is what can still pay the period. So the cycle of the running period is due again, never on the day of the
     * last attempt, and the run collects it as it collects any cycle: announced first where the mandate draws a direct
     * debit. A refusal leaves the ladder spent, and only another change of the default mandate plans an attempt after that.
     */
    private function rearmExhaustedLadders(CarbonInterface $moment): void
    {
        $stalled = Subscription::model()::query()
            ->where('provider', $this->provider)
            ->where('status', SubscriptionState::PastDue->value)
            ->whereNull('scheduled_processing_at')
            ->where(static fn (Builder $open): Builder => $open
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>', $moment->copy()->utc()))
            ->lazyById();

        foreach ($stalled as $subscription) {
            try {
                $this->rearmExhaustedLadder($subscription, $moment);
            } catch (Throwable $failure) {
                Log::error('billing: a past-due cycle could not be planned again', [
                    'subscription' => $subscription->getKey(),
                    'provider' => $this->provider,
                    'reason' => $failure->getMessage(),
                ]);
            }
        }
    }

    /** One subscription of {@see self::rearmExhaustedLadders()}. */
    private function rearmExhaustedLadder(Subscription $subscription, CarbonInterface $moment): void
    {
        $failed = Order::model()::query()
            ->where('status', OrderStatus::Failed)
            ->where('subscription_id', $subscription->getKey())
            ->where('period_start', $subscription->current_period_start)
            ->orderByDesc('id')
            ->first();

        $lastAttempt = $failed instanceof Order ? $failed->processed_at : null;

        if (! $failed instanceof Order || ! $lastAttempt instanceof CarbonInterface) {
            return;
        }

        $mandate = PaymentMandate::defaultFor($subscription->owner_type, $subscription->owner_id, $this->provider);
        $changed = $mandate instanceof PaymentMandate ? $mandate->updated_at : null;

        // Changed after the last attempt, and not after this run: a run dated earlier reads no mandate from its future.
        if (! $mandate instanceof PaymentMandate || ! $this->chargeableOffSession($mandate) || ! $changed instanceof CarbonInterface
            || ! $changed->greaterThan($lastAttempt) || $changed->greaterThan($moment)) {
            return;
        }

        // Never a second attempt on the day of the last one.
        $earliest = $lastAttempt->copy()->utc()->addDay()->startOfDay();
        $at = $earliest->greaterThan($moment) ? $earliest : $moment->copy()->utc();

        // Only while nothing else planned the subscription since it was read, so a payment that settled in between keeps
        // the run it planned. Written in the format the model writes its moments in.
        $planned = Subscription::model()::query()
            ->whereKey($subscription->getKey())
            ->where('status', SubscriptionState::PastDue->value)
            ->whereNull('scheduled_processing_at')
            ->update(['scheduled_processing_at' => $subscription->fromDateTime($at)]);

        if ($planned === 1) {
            Log::info('billing: a new default mandate plans one more attempt on a cycle the dunning gave up on', [
                'subscription' => $subscription->getKey(),
                'order' => $failed->id,
                'at' => $at->toIso8601String(),
            ]);
        }
    }

    /**
     * End the subscriptions an earlier cancellation left running, without billing the period it left open.
     *
     * A cancellation keeps its last cycle on the schedule. A row canceled under a release before 0.38.0 had
     * its schedule cleared outright, so no cycle closes its period and nothing ends it: it stays `active` past
     * its end, reads as a live subscription, and is never billed again. Those rows are ended here, once, when
     * the run meets them.
     *
     * Without collecting their last period, and deliberately. That money is late by weeks or months, the
     * customer was never told it would come, and a debit nobody announced is the worse of the two outcomes.
     * Each one is logged, so an operator who wants to bill it can.
     *
     * A subscription in arrears whose ladder has run out ends here as well, once a cancellation gave it an end that
     * has come. No attempt is planned for it any more, so nothing else would ever move it, and it would count as in
     * arrears for good. Its unpaid period stays unpaid, as the failed order says.
     */
    private function endLapsedCancellations(Carbon $moment): void
    {
        $lapsed = Subscription::model()::query()
            ->where('provider', $this->provider)
            ->whereNull('scheduled_processing_at')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $moment->utc())
            ->whereIn('status', [
                SubscriptionState::Active->value,
                SubscriptionState::Grace->value,
                SubscriptionState::Trialing->value,
                SubscriptionState::PastDue->value,
            ])
            ->lazyById();

        foreach ($lapsed as $subscription) {
            $inArrears = $subscription->status === SubscriptionState::PastDue->value;

            $subscription->update(['status' => SubscriptionState::Ended->value]);

            $message = $inArrears
                ? 'billing: a canceled subscription in arrears had no attempt left; ended with its period unpaid'
                : 'billing: a canceled subscription had run past its end; ended without collecting its last period';

            Log::warning($message, [
                'subscription' => $subscription->getKey(),
                'provider' => $this->provider,
                'ends_at' => $subscription->ends_at?->toIso8601String(),
            ]);
        }
    }

    /**
     * The plan price for the days of the period the subscription runs, which is all of them unless it was
     * canceled to a moment inside the period.
     *
     * In arrears the order is the bill for the days the customer had: up to that moment, counted in whole days,
     * with the minor unit that does not divide staying with the days that were provided. That is the split a
     * prorated cancellation refunds against on a driver that collects in advance, from the other side, so the
     * two drivers charge a customer the same amount for the same days. Collected in advance, a period is paid
     * when it begins, so this prices only a period whose payment never succeeded and that ended early: the days
     * the customer had, the same way.
     *
     * A subscription whose lines a `CycleItemPricer` builds is billed from those lines, and the pricer reads
     * the end off the row itself: this reprices the plan line the engine builds, and nothing else.
     */
    private function planForTheDaysProvided(Subscription $subscription, Money $plan): Money
    {
        $start = $subscription->current_period_start;
        $periodEnd = $subscription->current_period_end;
        $endsAt = $subscription->endInsideItsPeriod();

        if (! $endsAt instanceof Carbon || ! $start instanceof Carbon || ! $periodEnd instanceof Carbon) {
            return $plan;
        }

        $days = (int) round($start->diffInDays($periodEnd));

        if ($days < 1) {
            return $plan;
        }

        return $plan->minus(ProratedTermRefund::unusedPortion($plan, (int) floor($start->diffInDays($endsAt)), $days));
    }

    /**
     * What the next cycle of this subscription comes to, assembled the way the cycle assembles it and written
     * nowhere.
     *
     * The same plan, lines, steps, trial waiver and coupon as {@see self::processCycle()}, so a preview and the
     * order that follows agree. Two things differ on purpose: the coupon is priced without counting its cycle
     * ({@see CycleCouponApplier::preview()}), and no credit is spent, because the cycle offsets credit against
     * this total when it runs and a preview of the invoice shows the invoice.
     *
     * Null for a tier without a price, the subscription the cycle leaves for an operator rather than guessing.
     */
    public function preview(Subscription $subscription): ?Money
    {
        $plan = $this->planFor($subscription);

        if (! $plan instanceof Money) {
            return null;
        }

        return $this->totalOf($this->assembleDrafts($subscription, $plan, false), $plan->currency);
    }

    /**
     * Announce the direct debits of the cycles due within the notice period, so each is drawn on its due day.
     *
     * A cycle due in fewer days than its mandate's notice period is announced at once and waits for the period when
     * it falls due; one due further out is left for a later run. The amount announced is the one the cycle will
     * collect after the owner's credit, assembled the way the cycle assembles it, and for a subscription collected in
     * advance that is the period the due run opens. A subscription whose newest notice already names that amount is
     * covered, so a subscription whose amount stays the same is announced once.
     */
    private function announceUpcomingDirectDebits(Carbon $moment): void
    {
        if (! $this->notices instanceof PreNotifications || ! $this->rails instanceof CollectsDirectDebits) {
            return;
        }

        $now = $moment->copy()->utc();

        $upcoming = Subscription::model()::query()
            ->where('provider', $this->provider)
            ->whereIn('status', Subscription::COLLECTED_STATES)
            ->where('scheduled_processing_at', '>', $now)
            ->where('scheduled_processing_at', '<=', $now->copy()->addDays($this->notices->longestDays())->endOfDay());

        foreach ((clone $upcoming)->lazyById() as $listed) {
            try {
                // Read again just before it is announced: the announcements ahead of this one take a while, and
                // meanwhile the subscription may have ended, with `cancelNow()` for one.
                $subscription = (clone $upcoming)->whereKey($listed->getKey())->first();

                if ($subscription instanceof Subscription) {
                    $this->announceAhead($subscription, $now);
                }
            } catch (Throwable $failure) {
                Log::error('billing: an upcoming direct debit could not be announced', [
                    'subscription' => $listed->getKey(),
                    'provider' => $this->provider,
                    'reason' => $failure->getMessage(),
                ]);
            }
        }
    }

    /** Announce one upcoming cycle's debit, where its mandate draws direct debits and no notice names its amount yet. */
    private function announceAhead(Subscription $subscription, Carbon $now): void
    {
        $due = $subscription->scheduled_processing_at;
        $mandate = PaymentMandate::defaultFor($subscription->owner_type, $subscription->owner_id, $this->provider);

        if (! $due instanceof Carbon || ! $mandate instanceof PaymentMandate || ! $this->chargeableOffSession($mandate)
            || ! $this->notices instanceof PreNotifications || ! $this->rails instanceof CollectsDirectDebits
            || ! $this->notices->drawsDirectDebit($this->rails, $mandate)
            || $due->greaterThan($now->copy()->addDays($this->notices->daysFor($mandate))->endOfDay())) {
            return;
        }

        $total = $this->previewOfTheDueRun($subscription);

        if (! $total instanceof Money) {
            return;
        }

        $amount = $this->afterCredit($subscription, $total);

        if ($amount->isPositive() && ! $this->notices->names($this->notices->forCycles($mandate, $subscription), $amount)) {
            $this->notices->announce($this->rails, $mandate, $amount, $due, $this->ownerOf($subscription), $subscription);
        }
    }

    /**
     * Whether a cycle that is due may be charged now, as far as the notice of a direct debit decides it.
     *
     * True where nothing is drawn by direct debit. Otherwise the debit has to be named by a notice whose day has come:
     * the newest notice of the subscription's cycles, or, for the retry of a cycle the bank returned, an unused notice
     * for that order, so each retry is announced on its own. Without one the debit is announced now. A debit that has
     * to wait moves the subscription's next run to the day its notice allows, and nothing is claimed in between.
     */
    private function directDebitAnnounced(Subscription $subscription, Money $total, Carbon $moment): bool
    {
        if (! $this->notices instanceof PreNotifications || ! $this->rails instanceof CollectsDirectDebits) {
            return true;
        }

        $retry = Order::model()::query()
            ->where('subscription_id', $subscription->getKey())
            ->where('period_start', $subscription->current_period_start)
            ->where('status', OrderStatus::Failed)
            ->first();

        // A cycle the default could not pay that waits for the owner's fallback announces the fallback's debit. The
        // default was just refused, and a notice naming it would announce a debit nobody is going to draw.
        $mandate = $retry instanceof Order && $retry->fallback_attempt === FallbackAttempt::Due
            ? $this->fallbackHandedTo($subscription, $retry)
            : PaymentMandate::defaultFor($subscription->owner_type, $subscription->owner_id, $this->provider);

        if (! $mandate instanceof PaymentMandate || ! $this->chargeableOffSession($mandate) || ! $this->notices->drawsDirectDebit($this->rails, $mandate)) {
            return true;
        }

        $amount = $this->afterCredit($subscription, $total);

        if (! $amount->isPositive()) {
            return true;
        }

        $notice = $retry instanceof Order
            ? $this->notices->forCharge($mandate, $retry)
            : $this->notices->forCycles($mandate, $subscription);

        if (! $notice instanceof DirectDebitNotice || ! $this->notices->names($notice, $amount)) {
            try {
                $notice = $this->notices->announce(
                    $this->rails,
                    $mandate,
                    $amount,
                    $moment,
                    $this->ownerOf($subscription),
                    $subscription,
                    $retry instanceof Order ? $retry : null,
                );
            } catch (Throwable $refused) {
                // The run may have opened the period it collects already, which scheduled the next run at that
                // period's end. A refused message would then leave the period to that run, collected late and
                // never announced, so the cycle stays due and the next run announces it again.
                $this->planTheNextRun($subscription, $moment);

                throw $refused;
            }
        }

        if (! $notice instanceof DirectDebitNotice) {
            // Nobody to tell, so nothing announced the debit, and it waits rather than being drawn unannounced.
            Log::warning('billing: a direct debit waits, its notice has nobody to go to', [
                'subscription' => $subscription->getKey(),
            ]);

            return false;
        }

        if ($this->notices->allowsOn($notice, $moment)) {
            return true;
        }

        $this->planTheNextRun($subscription, $notice->debit_on->copy()->startOfDay());

        Log::info('billing: a direct debit waits for the day its notice allows', [
            'subscription' => $subscription->getKey(),
            'debit_on' => $notice->debit_on->toDateString(),
        ]);

        return false;
    }

    /**
     * Whether a charge of its own may be drawn now, as far as the notice of a direct debit decides it: true to draw it,
     * false to wait for its day, null where the notice has nobody to go to.
     *
     * True where nothing is drawn by direct debit. Otherwise a charge that no unused notice names is announced and stays
     * open until the day that notice allows, when the run collects it ({@see self::collectAnnouncedCharges()}). A
     * notice covers one debit, so a charge whose debit the bank returned is announced again before it is drawn.
     */
    private function chargeAnnounced(Order $charge, PaymentMandate $mandate): ?bool
    {
        if (! $this->notices instanceof PreNotifications || ! $this->rails instanceof CollectsDirectDebits
            || ! $this->notices->drawsDirectDebit($this->rails, $mandate) || ! $charge->total()->isPositive()) {
            return true;
        }

        $notice = $this->notices->forCharge($mandate, $charge);

        if (! $notice instanceof DirectDebitNotice || ! $this->notices->names($notice, $charge->total())) {
            // Another run may have claimed the charge since this one listed it, which used its notice up. Announcing
            // then would tell the payer of a debit that is already on its way, and leave a notice for a further one.
            if ($charge->refresh()->status !== OrderStatus::Open) {
                return false;
            }

            $notice = $this->notices->announce(
                $this->rails,
                $mandate,
                $charge->total(),
                Carbon::now(),
                $this->ownerFor($charge->owner_type, $charge->owner_id),
                null,
                $charge,
            );
        }

        return $notice instanceof DirectDebitNotice ? $this->notices->allowsOn($notice, Carbon::now()) : null;
    }

    /**
     * Collect the open charges of their own whose notice allows them today: the rest of a period, a late fee, a charge
     * on the mandate, or a retry that waited for the day it was announced for.
     *
     * Only a charge whose notice is unused is collected here. A late fee nobody tried to draw yet keeps waiting for the
     * owner's next paid cycle, as it always has, and so does a charge whose debit the bank returned, until a rung of its
     * ladder announces it again where no subscription of the owner runs ({@see self::retryOpenCharges()}). A charge whose
     * ladder has run out is not collected here, whatever notice it still holds. One whose mandate is gone on its day is
     * left open as any attempt without a mandate is ({@see self::collectNow()}).
     */
    private function collectAnnouncedCharges(Carbon $moment): void
    {
        if (! $this->notices instanceof PreNotifications) {
            return;
        }

        $announced = DirectDebitNotice::model()::query()
            ->where('provider', $this->provider)
            ->whereNotNull('order_id')
            // A used notice announces nothing more, whatever became of the debit it was used for.
            ->whereNull('drawn_at')
            // Before the start of the next day rather than up to today: a date cast is written with its time, and SQLite
            // compares `2026-05-13 00:00:00` with `2026-05-13` as text, so the day the notice allows would not count.
            ->where('debit_on', '<', $moment->copy()->utc()->addDay()->toDateString())
            ->pluck('order_id')
            ->unique()
            ->all();

        if ($announced === []) {
            return;
        }

        $charges = $this->ofTheirOwn(Order::model()::query()
            ->whereIn('id', $announced)
            ->where('provider', $this->provider)
            ->where('status', OrderStatus::Open)
            // A ladder that ran out is over: no run draws its charge, not even on a day announced for it.
            ->where(static fn (Builder $ladder): Builder => $ladder
                ->whereNull('retry_since')
                ->orWhereNotNull('retry_at')))
            ->orderBy('id')
            ->get();

        foreach ($charges as $charge) {
            $this->collectNow($charge);
        }
    }

    /**
     * Try again the open charges of their own whose rung has come ({@see self::leaveOpen()}).
     *
     * A subscription of the owner that runs again collects them with its next paid cycle, so nothing is drawn here and
     * their ladders start over, which gives each a fresh ladder once that subscription ends. Each charge stands in a try
     * of its own, so one that throws does not hold up the others.
     */
    private function retryOpenCharges(CarbonInterface $moment): void
    {
        $charges = $this->ofTheirOwn(Order::model()::query()
            ->where('provider', $this->provider)
            ->where('status', OrderStatus::Open)
            ->where('retry_at', '<=', $moment->copy()->utc()))
            ->lazyById();

        foreach ($charges as $charge) {
            try {
                // Read again, because a run that overlaps this one may have tried it since it was listed.
                if ($charge->refresh()->retry_at?->lessThanOrEqualTo($moment) !== true) {
                    continue;
                }

                if ($charge->ownerHasARunningSubscription()) {
                    $charge->update($this->ladderFromNow());
                } else {
                    $this->collectNow($charge);
                }
            } catch (Throwable $failure) {
                Log::error('billing: an open charge could not be tried again', [
                    'order' => $charge->getKey(),
                    'provider' => $this->provider,
                    'reason' => $failure->getMessage(),
                ]);
            }
        }
    }

    /**
     * Collect a charge of its own now against the owner's default mandate, and answer why where it was not collected: the
     * reason the provider gave, `nobody_to_notify`, or `no_usable_mandate`, each of which leaves it open.
     */
    private function collectNow(Order $charge): ?string
    {
        $mandate = PaymentMandate::defaultFor($charge->owner_type, $charge->owner_id, $this->provider);

        if ($mandate instanceof PaymentMandate && $this->chargeableOffSession($mandate)) {
            return $this->collectChargeOfItsOwn($charge, $mandate);
        }

        $this->leaveUncollected($charge, 'no_usable_mandate');

        return 'no_usable_mandate';
    }

    /** Leave a charge of its own open that nothing was drawn for, where it is still open. */
    private function leaveUncollected(Order $charge, string $reason): void
    {
        BillingConnection::connection()->transaction(function () use ($charge, $reason): void {
            // Under the lock, because a payment page may hold the charge since it was read.
            if (Order::model()::query()->whereKey($charge->getKey())->lockForUpdate()->first()?->status === OrderStatus::Open) {
                $this->leaveOpen($charge->refresh(), $reason);
            }
        });
    }

    /**
     * Leave a charge of its own open that was not collected, and keep its ladder: after the provider refused it, where
     * the owner has no mandate that can be charged or nobody to announce a direct debit to, and where its claim was
     * released.
     *
     * While a subscription of the owner runs, its next paid cycle collects the charge, and the ladder starts over from
     * now. Without one, the ladder runs from the first failure on the rungs of `billing.dunning`, as a cycle's does, and a
     * direct debit announced for the charge and still waiting for its day keeps it open. Once the last rung has passed and
     * no such debit waits, {@see ChargeLeftOpen} says that the charge stays open. No mail, fee or interest of the dunning
     * comes with it.
     *
     * A charge of a subscription ended with nothing more owed is closed as failed instead ({@see WaivedOrders}).
     */
    private function leaveOpen(Order $charge, string $reason): void
    {
        $waiver = WaivedOrders::waiverOf($charge);

        if ($waiver instanceof Subscription) {
            // Nothing is owed for it any more, so it is closed rather than opened again, whatever brought it here, and
            // the credit it had spent goes back with it.
            BillingConnection::connection()->transaction(function () use ($charge): void {
                $this->returnSpentCreditTo($this->ownerFor($charge->owner_type, $charge->owner_id), $charge);
                $charge->update(['status' => OrderStatus::Failed, 'processed_at' => Carbon::now()]);
            });

            Log::info('billing: a charge is closed, because its subscription was ended with nothing more owed', [
                'subscription' => $waiver->getKey(),
                'order' => $charge->id,
            ]);

            return;
        }

        $open = ['status' => OrderStatus::Open, 'payment_reference' => null];

        if ($charge->ownerHasARunningSubscription()) {
            $charge->update([...$open, ...$this->ladderFromNow()]);

            return;
        }

        // A ladder that ran out stays run out, as where a payment page opened later expires: nothing new is said.
        if ($charge->retry_since instanceof CarbonInterface && ! $charge->retry_at instanceof CarbonInterface) {
            $charge->update($open);

            return;
        }

        $since = $charge->retry_since ?? Carbon::now();
        $next = $this->nextAttemptAfter($since) ?? $this->dayOfTheWaitingDebit($charge);

        $charge->update([...$open, 'retry_since' => $since, 'retry_at' => $next]);

        if (! $next instanceof CarbonInterface) {
            Event::dispatch(new ChargeLeftOpen($charge, $reason));
        }
    }

    /** The start of the day a direct debit announced for this charge still waits for, or null where none does. */
    private function dayOfTheWaitingDebit(Order $charge): ?CarbonInterface
    {
        $notice = $this->notices?->waitingFor($charge);

        return $notice instanceof DirectDebitNotice ? Carbon::parse($notice->debit_on->toDateString(), 'UTC') : null;
    }

    /**
     * A ladder that starts now, as the two columns of an order hold it: empty where the ladder has no rung.
     *
     * @return array{retry_since: ?Carbon, retry_at: ?Carbon}
     */
    private function ladderFromNow(): array
    {
        $now = Carbon::now();
        $next = $this->nextAttemptAfter($now);

        return ['retry_since' => $next instanceof CarbonInterface ? $now : null, 'retry_at' => $next];
    }

    /**
     * The next charge of this subscription: the day of the run that collects it, and what that run collects before
     * credit, assembled as the cycle assembles it and written nowhere.
     *
     * Mostly that is the run due next ({@see self::previewOfTheDueRun()}). A subscription collected in arrears whose
     * period is a free trial is the exception: the run at the end of the trial collects nothing, so the first charge is
     * the run at the end of the period after it, and that period is priced and dated instead.
     *
     * Null where nothing is scheduled, where the subscription ends before it is charged again, or where its tier has no
     * price.
     */
    public function previewNextCharge(Subscription $subscription): ?UpcomingInvoicePreview
    {
        $due = $subscription->scheduled_processing_at;
        $periodEnd = $subscription->current_period_end;

        if (! $due instanceof Carbon) {
            return null;
        }

        if (! $subscription->collectsInAdvance() && $periodEnd instanceof Carbon && $this->periodWasCoveredByATrial($subscription)) {
            $endsAt = $subscription->ends_at;

            if ($endsAt instanceof Carbon && $endsAt->lessThanOrEqualTo($periodEnd)) {
                return null;
            }

            $next = $this->theNextPeriodOf($subscription, $periodEnd);
            $charged = $next->scheduled_processing_at;
            $amount = $this->preview($next);

            return $amount instanceof Money && $charged instanceof Carbon
                ? new UpcomingInvoicePreview($charged->toDateTimeImmutable(), $amount)
                : null;
        }

        $amount = $this->previewOfTheDueRun($subscription);

        return $amount instanceof Money ? new UpcomingInvoicePreview($due->toDateTimeImmutable(), $amount) : null;
    }

    /**
     * What the run due for this subscription will charge, assembled as the cycle assembles it and written nowhere.
     *
     * For a subscription collected in advance whose due run opens the next period, the next period is priced: the tier
     * a plan change scheduled to the end of this period asked for, the seats in force, every day of the new period. A
     * subscription that ends at that run is charged nothing. Every other run charges the period the subscription is in,
     * which {@see self::preview()} prices.
     */
    private function previewOfTheDueRun(Subscription $subscription): ?Money
    {
        $due = $subscription->scheduled_processing_at;
        $periodEnd = $subscription->current_period_end;

        if (! $subscription->collectsInAdvance() || ! $due instanceof Carbon || ! $periodEnd instanceof Carbon
            || $periodEnd->greaterThan($due) || ! $this->periodIsSettled($subscription)) {
            return $this->preview($subscription);
        }

        $endsAt = $subscription->ends_at;

        if ($endsAt instanceof Carbon && $endsAt->lessThanOrEqualTo($due)) {
            return null;
        }

        return $this->preview($this->theNextPeriodOf($subscription, $periodEnd));
    }

    /**
     * A copy of the subscription as the run at the end of its period leaves it, written nowhere: the next period, at the
     * tier a plan change scheduled to that end asked for and the interval that tier is sold at.
     */
    private function theNextPeriodOf(Subscription $subscription, Carbon $periodEnd): Subscription
    {
        $next = clone $subscription;
        $swapAt = $subscription->scheduled_swap_at;
        $tier = $subscription->scheduled_tier_key !== null && $swapAt instanceof Carbon && $swapAt->lessThanOrEqualTo($periodEnd)
            ? $subscription->scheduled_tier_key
            : $subscription->tier_key;

        $next->forceFill(['tier_key' => $tier]);
        [$interval, $kept] = $this->nextInterval($next, $tier !== $subscription->tier_key ? $tier : null, quietly: true);
        $next->forceFill(['billing_interval' => $kept]);
        $next->forceFill($next->nextCycle($interval));

        return $next;
    }

    /** What the payment method is charged of this total once the owner's credit, which the cycle spends first, is taken off. */
    private function afterCredit(Subscription $subscription, Money $total): Money
    {
        $owner = $this->ownerOf($subscription);

        if (! $owner instanceof Model || ! $total->isPositive()) {
            return $total;
        }

        $balance = $this->credit->balanceFor($owner, $total->currency);

        if (! $balance->isPositive()) {
            return $total;
        }

        return $balance->greaterThanOrEqual($total) ? Money::zero($total->currency) : $total->minus($balance);
    }

    /**
     * Assemble and collect one due cycle.
     *
     * The order is claimed and committed before the provider is called, so the claim survives whatever the
     * call does — including a timeout that leaves us not knowing whether money moved. On the next tick the
     * claim is already held, so the cycle is not re-billed; what it needs instead is reconciliation against
     * the provider, which is the webhook's job rather than this loop's.
     */
    private function processCycle(Subscription $subscription, Carbon $moment): void
    {
        if ($subscription->collectsInAdvance() && ! $this->opensThePeriodItCollects($subscription, $moment)) {
            return;
        }

        $plan = $this->planFor($subscription);

        if (! $plan instanceof Money) {
            // A subscription whose tier carries no price cannot be billed, and guessing an amount is the
            // one response worse than not billing. Left for the operator to see rather than advanced.
            Log::warning('billing: a due subscription has no priceable tier', [
                'subscription' => $subscription->getKey(),
                'tier' => $subscription->tier_key,
            ]);

            return;
        }

        $drafts = $this->assembleDrafts($subscription, $plan, true);
        $total = $this->totalOf($drafts, $plan->currency);

        // Pricing runs the application's own steps and can take a while, so the row is read once more before anything
        // is announced for this cycle. The claim reads it again, under its lock.
        if (! $this->stillAsPriced($subscription, $moment)) {
            return;
        }

        // Before the claim: a direct debit that was not announced in time is announced now and waits, and an order
        // claimed for it would sit in processing with nothing in flight.
        if (! $this->directDebitAnnounced($subscription, $total, $moment)) {
            return;
        }

        $order = $this->claimCycle($subscription, $total, $drafts, $moment);

        if (! $order instanceof Order) {
            return;
        }

        // The order says which mandate this run charges: the owner's fallback when the default could not pay the cycle
        // and the fallback is next, the default otherwise.
        $fallback = $order->fallback_attempt === FallbackAttempt::Due;
        $mandate = $fallback
            ? $this->fallbackHandedTo($subscription, $order)
            : PaymentMandate::defaultFor($subscription->owner_type, $subscription->owner_id, $this->provider);

        // Spent under the balance's own lock, and the charge derived from what actually moved — never from
        // a figure decided earlier and debited later. A refusal gives it back ({@see SpentCredit}),
        // which is the property that makes spending first safe.
        //
        // Spent before the mandate is asked for. A cycle the credit or a discount covers whole charges nothing, so it
        // needs no mandate, and asking first put a fully prepaid subscriber whose mandate was revoked into dunning.
        $owner = $this->ownerOf($subscription);
        $spend = $this->spendCredit($owner, $order, $total);
        $due = $total->minus($spend);

        // Asked before anything is collected from the claimed order or asked of the customer, because `cancelNow()` may
        // have ended the subscription since the claim. Nothing is owed then, and the credit just spent goes back.
        if ($this->closedAsWaived($subscription, $order)) {
            return;
        }

        // A trial's closing cycle costs nothing, as the days a trial covers carry no plan charge, so a zero due alone does
        // not end it as paid: without a usable mandate it ends as the card-less trial below, where it would otherwise turn
        // into an active subscription for nothing.
        $cardLessTrial = $subscription->status === SubscriptionState::Trialing->value
            && (! $mandate instanceof PaymentMandate || ! $this->chargeableOffSession($mandate))
            && $this->neverCollected($subscription);

        if ($due->isZero() && ! $cardLessTrial) {
            // A zero charge is not a small charge — providers refuse it — and a refusal here would put a
            // fully prepaid subscriber into dunning for having enough credit. Nothing moved at the
            // provider, but the credit did pay for the cycle, and it is already spent.
            $this->recordSuccess($subscription, $order, $total, null);

            return;
        }

        if ($fallback && (! $mandate instanceof PaymentMandate || ! $this->chargeableOffSession($mandate))) {
            // The fallback went away between the refusal and this run, removed or revoked. Nothing is left to try
            // before dunning, and the default is not charged a second time minutes after it failed. The credit spent
            // above goes back, as it does on any refusal.
            $this->returnSpentCreditTo($owner, $order);
            $order->update(['fallback_attempt' => FallbackAttempt::Refused]);
            $this->recordFailure($subscription, $order, $total, 'fallback_unavailable');

            return;
        }

        if (! $mandate instanceof PaymentMandate || ! $this->chargeableOffSession($mandate)) {
            // Something is left to collect and nothing can collect it, so the credit spent above goes back first:
            // whatever follows, a retry reassembles the cycle and must find the balance where the customer left it.
            $this->returnSpentCreditTo($owner, $order);

            // Two different people arrive here, and only one of them owes anything.
            //
            // A subscriber whose method was withdrawn or revoked is in arrears, and the ladder a refusal
            // starts is the right answer. A mandate on a method the provider cannot charge off-session is
            // the same situation arriving differently — sending it anyway spends a round trip to be told
            // what we already knew.
            //
            // Somebody whose card-less trial just ended is not that person. They were told no card was
            // needed, no payment was ever attempted with their consent, and no charge has ever succeeded on
            // this subscription. Dunning them mails "your payment failed" about money that never existed
            // and writes a delinquency entry against a prospect, which support then has to unwind. The
            // honest state is `incomplete` — the first payment is unconfirmed, access stops because the
            // free period is over, and no ladder starts.
            //
            // `incomplete_expired`, not `incomplete`, and the difference is the whole exit. Both clear the
            // schedule, so the sweep stops selecting a row nothing can be done about — but `incomplete` is
            // one of the states `LocalSubscriptionStarter::alreadySubscribed()` protects, and nothing in
            // the package re-arms the cleared schedule of such a row, which a new mandate does only for a
            // past-due one. A customer adding a payment method does not move it on either: adding a card
            // writes a mandate with no matching intent, which the mandate effect deliberately ignores, so an
            // `incomplete` row would sit there forever: no access, never charged, and the Subscribe button
            // refusing them by name. `incomplete_expired` means exactly what happened — the first payment was
            // abandoned — and the starter already reads it as not-a-subscription, so pressing Subscribe again
            // works and goes through a real checkout.
            //
            // That exit is only safe because a subscription trial is now once per owner; without it, coming
            // back would hand out another free trial, and again after that.
            if ($subscription->status === SubscriptionState::Trialing->value && $this->neverCollected($subscription)) {
                $subscription->update([
                    'status' => SubscriptionState::IncompleteExpired->value,
                    'scheduled_processing_at' => null,
                ]);

                $order->update(['status' => OrderStatus::Failed, 'processed_at' => Carbon::now()]);

                Log::info('billing: a trial ended with no payment method, so nothing was collected', [
                    'subscription' => $subscription->getKey(),
                    'order' => $order->id,
                ]);

                return;
            }

            // A default the provider cannot charge off-session is a default that cannot pay, and the fallback is the
            // owner's answer to exactly that.
            if ($this->handToTheFallback($subscription, $order, $mandate)) {
                return;
            }

            $this->recordFailure($subscription, $order, $total, 'no_usable_mandate');

            return;
        }

        if ($fallback) {
            // Written before the call, so the refusal, the settlement and a released claim all read that the fallback
            // was charged, whichever of them comes.
            $order->update(['fallback_attempt' => FallbackAttempt::Made]);
        }

        // Used up before the call, as for a charge of its own: a notice that names this order announces one debit of it,
        // so a further retry is announced again, whatever becomes of this one. A subscription's notices name no order.
        $this->notices?->markDrawn($order);

        $narrative = $this->narrate($subscription, $order);

        // Asked once more with nothing left to run before the call. The application's listeners on the order and the
        // lookup of the customer ran since the question above, and `cancelNow()` may have run meanwhile.
        if ($this->closedAsWaived($subscription, $order)) {
            return;
        }

        $result = $this->rails->offSessionCharge(
            $due,
            $mandate->toReference(),
            // A key of its own for the fallback. The default was charged under the order's id minutes ago, and a
            // provider still inside its idempotency window answers a second request under that key with the payment
            // it already refused.
            $fallback ? $order->id.'-fallback' : (string) $order->id,
            null,
            $narrative,
        );

        if ($result->successful) {
            $this->recordSuccess($subscription, $order, $due, $result->reference);

            return;
        }

        // Not settled is not refused, and reading only `successful` said it was. `ChargeResult` states the
        // distinction in its own comment — "`requiresAction` and `pending` are not failures" — and offers
        // `failed()` for exactly this branch. It was never asked.
        //
        // What that cost is the ordinary European path, not an edge case. A SEPA direct debit is Mollie's
        // main recurring method and sits at `open` for days. Every such cycle was booked as a failure: the
        // credit handed back, the subscription moved to past_due, and the customer mailed "your payment
        // failed" while their money was on its way. Then the dunning ladder, whose rungs are measured in
        // days, retried it — by which time every provider's idempotency window has closed, so the retry is
        // a second real charge. The subscriber pays one cycle twice and is dunned in between.
        //
        // So the cycle is held instead. The order keeps the provider's reference and stays `processing`,
        // which is what that status means; the credit stays spent, because the payment it paid for is
        // still live; and nothing is dunned, because nothing has been refused. Settling it is the webhook's
        // job ({@see self::settle()}), and so is turning it into a real failure if the debit bounces.
        if (! $result->failed()) {
            $order->update(['payment_reference' => $result->reference]);

            Log::info('billing: a cycle charge is in flight and has not settled yet', [
                'subscription' => $subscription->getKey(),
                'order' => $order->id,
                'reference' => $result->reference,
            ]);

            return;
        }

        // Read again, because `cancelNow()` may have ended the subscription while the provider answered. Nothing is
        // owed for the cycle then, so no fallback is tried and nobody is dunned.
        $waiver = WaivedOrders::waiverOf($order);

        if ($waiver instanceof Subscription) {
            // The order keeps the reference, so that the provider's report of this refusal finds it waived.
            $order->update(['payment_reference' => $result->reference]);
            $this->closeRefusedCycle($order, $waiver);

            return;
        }

        // Before recordFailure, so the balance is whole again by the time the ladder is scheduled: the
        // retry reassembles this cycle from scratch and must find the credit where the customer left it.
        $this->returnSpentCreditTo($owner, $order);

        // A refused default hands the cycle to the owner's fallback once, before any dunning. A refused fallback ends
        // that: the ladder takes the cycle, and its retries go to the default again.
        if ($fallback) {
            $order->update(['fallback_attempt' => FallbackAttempt::Refused]);
        } elseif ($this->handToTheFallback($subscription, $order, $mandate)) {
            return;
        }

        $this->recordFailure($subscription, $order, $due, $result->failureReason ?? 'charge_refused');
    }

    /**
     * Bring a subscription collected in advance to the period its next payment is for, or end it. False when it
     * ended and nothing is to be collected.
     *
     * Due inside its period, the subscription is collected for that period: the first one after it started, or the
     * retry the dunning ladder scheduled. A period that has run out was paid when it began, or was a free trial, so
     * the next one opens here, at the tier a plan change scheduled to this moment asked for. A period that ran out
     * unpaid stays the one to collect, as a retry in arrears does: the cycle never moves past money still owed.
     *
     * A subscription whose end has come ends here once its period is settled. One that ends with its period unpaid
     * is collected first, for the days it ran up to its end, and ends on the run after that payment.
     */
    private function opensThePeriodItCollects(Subscription $subscription, Carbon $moment): bool
    {
        $endsAt = $subscription->ends_at;
        $periodEnd = $subscription->current_period_end;
        $settled = $this->periodIsSettled($subscription);

        if ($endsAt instanceof Carbon && $endsAt->lessThanOrEqualTo($moment) && $settled) {
            $subscription->update([
                'status' => SubscriptionState::Ended->value,
                'scheduled_processing_at' => null,
                ...self::ARREARS_CLEARED,
            ]);

            return false;
        }

        if ($periodEnd instanceof Carbon && $periodEnd->lessThanOrEqualTo($moment) && $settled) {
            $tier = $subscription->tier_key;
            $this->takeTheScheduledTier($subscription, $periodEnd);
            $this->advanceIntoTheNextPeriod($subscription, $subscription->tier_key !== $tier ? $subscription->tier_key : null);
        }

        return true;
    }

    /**
     * Whether the period the subscription is in needs no payment any more: one of its orders was paid, or the period
     * was a free trial.
     */
    private function periodIsSettled(Subscription $subscription): bool
    {
        return $this->periodWasCoveredByATrial($subscription)
            || Order::model()::query()
                ->where('subscription_id', $subscription->getKey())
                ->where('period_start', $subscription->current_period_start)
                ->where('status', OrderStatus::Paid)
                ->exists();
    }

    /**
     * Move to the tier a plan change scheduled to the end of this period asked for, before the next period is opened
     * and charged.
     *
     * The run applies scheduled changes after the cycle, and in arrears the order does not matter: the cycle that
     * closes the period prices it by the days each tier held. In advance it does, because the next period is paid
     * the moment it opens, and charging it at the tier the customer just left would take the old price for a period
     * at the new one. So the cycle applies a change due by the period's end itself. The period then follows the new
     * tier's interval, and the change is recorded as the run records the changes it applies.
     */
    private function takeTheScheduledTier(Subscription $subscription, Carbon $periodEnd): void
    {
        $tier = $subscription->scheduled_tier_key;
        $at = $subscription->scheduled_swap_at;

        if ($tier === null || ! $at instanceof Carbon || $at->greaterThan($periodEnd)) {
            return;
        }

        $subscription->update(['tier_key' => $tier]);
        $subscription->cancelScheduledSwap();

        $owner = $this->ownerOf($subscription);

        if ($owner instanceof Model) {
            $this->events?->record('billing.scheduled_swap_applied', $owner, ['tier' => $tier], AuditSource::System);
        }
    }

    /**
     * Close a cycle whose charge has finally settled at the provider.
     *
     * The half that did not exist. Until now the only writer of a paid order was {@see self::recordSuccess()}
     * inside the synchronous tick, so a charge that settled later — every bank debit — had nowhere to land.
     * That is why the pending branch above could not hold the order: holding it would have stranded
     * it. The two are one change.
     *
     * Public because a webhook effect calls it, and deliberately the only thing that is: the effect stays a
     * lookup and a handoff, and every decision about the cycle's state stays in the engine that owns it.
     *
     * Matched on the provider's reference rather than an order id in metadata. It is what the payment
     * event carries, it is unique at the provider, and it is already on the row — a second identifier
     * threaded through the webhook would be a second version of the same fact.
     *
     * A reference that matches nothing is not an error. Every driver's payment events reach every
     * registered effect, so this is asked about one-time charges, add-ons and other installs' rows all day;
     * answering "not mine" is the only thing that can be right.
     */
    public function settle(string $paymentReference, ?string $currency = null): void
    {
        $order = $this->cycleInFlight($paymentReference);

        if (! $order instanceof Order) {
            // Not a cycle. A late fee, the rest of a period charged for a change inside it and a charge on the mandate
            // are the other orders this engine charges, and they close on their own terms: paid and documented, with no
            // period to advance.
            $charge = $this->chargeOfItsOwnInFlight($paymentReference);

            if ($charge instanceof Order) {
                $this->closeChargeOfItsOwn($charge, $paymentReference);
            }

            return;
        }

        $subscription = Subscription::model()::query()->find($order->subscription_id);

        if (! $subscription instanceof Subscription) {
            // The subscription was erased while its charge was in flight. Nothing to advance, and leaving
            // the order `processing` would keep it in the recovery's sight forever — so it is closed with
            // what actually happened to the money.
            $order->update(['status' => OrderStatus::Paid, 'processed_at' => Carbon::now()]);

            return;
        }

        $this->recordSuccess(
            $subscription,
            $order,
            Money::of($order->total_minor, $currency ?? $order->currency),
            $paymentReference,
        );
    }

    /**
     * Give back the credit this order already spent, read from the order's own line.
     *
     * The line is written in the same transaction as the debit, so a line that is still there means the
     * ledger was never credited back — one fact in one place, rather than a second record that drifts the
     * first time either is written alone.
     */
    private function returnSpentCredit(Subscription $subscription, Order $order): void
    {
        $this->returnSpentCreditTo($this->ownerOf($subscription), $order);
    }

    /**
     * The same return, keyed by the owner rather than by a subscription.
     *
     * A cycle can outlive the subscription that started it, and the credit it spent is still the customer's
     * money — so a caller holding only the order resolves the owner from the morph pair the order carries
     * and comes in here. {@see SpentCredit} is the one place that gives credit back.
     */
    private function returnSpentCreditTo(?Model $owner, Order $order): void
    {
        new SpentCredit($this->credit)->giveBack($owner, $order);
    }

    /**
     * Close a cycle that is not collected and nobody is dunned for: it was refused and its subscription is gone, or the
     * subscription was ended with nothing more owed: before the provider was asked, while it answered, or while the
     * failure was written. The credit it spent goes back to the owner the order names. Given the subscription that waived
     * a refused cycle, it logs that.
     */
    private function closeRefusedCycle(Order $order, ?Subscription $subscription): void
    {
        BillingConnection::connection()->transaction(function () use ($order): void {
            $this->returnSpentCreditTo($this->ownerFor($order->owner_type, $order->owner_id), $order);
            $order->update(['status' => OrderStatus::Failed, 'processed_at' => Carbon::now()]);
        });

        if ($subscription instanceof Subscription) {
            Log::info('billing: a refused cycle is not collected again, because its subscription was ended with nothing more owed', [
                'subscription' => $subscription->getKey(),
                'order' => $order->id,
            ]);
        }
    }

    /**
     * Close the claimed cycle instead of charging it where `cancelNow()` ended its subscription with nothing more owed,
     * and say whether it did. The credit spent on it goes back.
     */
    private function closedAsWaived(Subscription $subscription, Order $order): bool
    {
        if (! WaivedOrders::waiverOf($order) instanceof Subscription) {
            return false;
        }

        $this->closeRefusedCycle($order, null);

        Log::info('billing: a cycle is not charged, because its subscription was ended with nothing more owed', [
            'subscription' => $subscription->getKey(),
            'order' => $order->id,
        ]);

        return true;
    }

    /**
     * Turn a cycle whose in-flight charge came back refused into a real failure.
     *
     * A bank debit can bounce days after it was accepted, and that is the moment dunning belongs to — not
     * the moment the payment was created. The credit goes back here for the same reason it does on a
     * synchronous refusal: the retry reassembles the cycle from scratch and must find the balance where the
     * customer left it.
     */
    public function fail(string $paymentReference, string $reason = 'charge_refused'): void
    {
        $order = $this->cycleInFlight($paymentReference);

        if (! $order instanceof Order) {
            // A refused late fee is open again, and nobody is dunned for it, as is the rest of a period whose change
            // already took effect, and a charge on the mandate. The next paid cycle collects it, or the rungs of its ladder
            // try it where no subscription runs. The reference goes, so the next attempt is a charge of its own and a claim
            // that dies before it reads as abandoned.
            $charge = $this->chargeOfItsOwnInFlight($paymentReference);

            if ($charge instanceof Order) {
                $this->leaveOpen($charge, $reason);
            }

            return;
        }

        $subscription = Subscription::model()::query()->find($order->subscription_id);

        if (! $subscription instanceof Subscription || WaivedOrders::covers($subscription, $order)) {
            $this->closeRefusedCycle($order, $subscription);

            return;
        }

        $this->returnSpentCredit($subscription, $order);

        // The turn a synchronous refusal takes: a bounced default hands the cycle to the fallback once, and a bounced
        // fallback leaves it to dunning. The order does not record which mandate it charged, and the default is the
        // one a charge that is not the fallback's went to.
        if ($order->fallback_attempt === FallbackAttempt::Made) {
            $order->update(['fallback_attempt' => FallbackAttempt::Refused]);
        } elseif ($this->handToTheFallback($subscription, $order, PaymentMandate::defaultFor($subscription->owner_type, $subscription->owner_id, $this->provider))) {
            return;
        }

        $this->recordFailure($subscription, $order, Money::of($order->total_minor, $order->currency), $reason);
    }

    /**
     * Open a collected cycle again because its payer took the payment back.
     *
     * A direct debit can be taken back for weeks after it settled, and the period it paid is then unpaid while the
     * subscription reads as paid up. Where the subscription is still in that period and the whole payment came back,
     * the cycle is failed as a bounced debit fails it, and the dunning collects that same order again; its invoice
     * stands, and the issuer raises none a second time for an order that has one. Where the period is over, the order
     * of the next one may be paid already and a retry of the cycle would collect that one instead, so the amount taken
     * back becomes a charge of its own, collected on the mandate the way a late fee is and announced first where the
     * mandate is a direct debit. The subscription is in arrears until that charge is paid. The same holds where only
     * part of the payment came back, because a retry of the cycle would collect all of it.
     *
     * The order of a period whose whole payment came back is failed in both cases, because its money is gone. One that
     * kept part of it stays paid: the charge of its own says what is missing.
     *
     * Where the subscription is gone, or `cancelNow()` waived the cycle ({@see WaivedOrders}), nobody is dunned and
     * nothing is collected again: the order is failed where the whole payment came back, and nothing else changes.
     *
     * A reference that names no collected cycle of this engine is not an error: a chargeback of an add-on, a purchase
     * or another install's payment reaches this as well, and leaves every subscription as it is.
     *
     * @param  Money  $amount  what the payer took back, which can be less than the payment
     * @param  string|null  $chargebackReference  the provider's id of the chargeback, which keeps a second one apart
     */
    public function chargedBack(string $paymentReference, Money $amount, ?string $chargebackReference = null): void
    {
        $order = $this->paidCycle($paymentReference);

        if (! $order instanceof Order || ! $amount->isPositive()) {
            return;
        }

        $whole = $amount->currency === $order->currency && $amount->minorUnits >= (int) $order->total_minor;
        $subscription = Subscription::model()::query()->find($order->subscription_id);

        if (! $subscription instanceof Subscription || WaivedOrders::covers($subscription, $order)) {
            // The subscription is gone, or it was ended with nothing more owed, so nobody is dunned and nothing is
            // collected again. The order says what happened to its money.
            if ($whole) {
                $order->update(['status' => OrderStatus::Failed, 'processed_at' => Carbon::now()]);
            }

            if ($subscription instanceof Subscription) {
                Log::info('billing: a payment taken back is not collected again, because its subscription was ended with nothing more owed', [
                    'subscription' => $subscription->getKey(),
                    'order' => $order->id,
                ]);
            }

            return;
        }

        $current = $subscription->current_period_start;

        if ($whole && $order->period_start instanceof Carbon && $current instanceof Carbon && $order->period_start->equalTo($current)) {
            // The dunning collects the cycle again under a payment of its own, so the cycle names the chargeback that
            // failed it, where a reversal of the chargeback finds it.
            $order->update(['chargeback_reference' => $chargebackReference ?? $paymentReference]);
            $this->returnSpentCredit($subscription, $order);
            $this->recordFailure($subscription, $order, $amount, 'charged_back');

            return;
        }

        $reference = $this->chargebackReferenceOf($subscription).($chargebackReference ?? $paymentReference);

        if (Order::model()::query()->where('provider', $this->provider)->where('reference', $reference)->exists()) {
            return;
        }

        $charge = BillingConnection::connection()->transaction(function () use ($subscription, $order, $amount, $whole, $reference): Order {
            if ($whole) {
                $order->update(['status' => OrderStatus::Failed, 'processed_at' => Carbon::now()]);
            }

            $charge = Order::model()::query()->create([
                'owner_type' => $subscription->owner_type,
                'owner_id' => $subscription->owner_id,
                'provider' => $this->provider,
                'total_minor' => $amount->minorUnits,
                'currency' => $amount->currency,
                'status' => OrderStatus::Open,
                'reference' => $reference,
            ]);

            $charge->items()->create(new OrderItemDraft($this->takenBackText($subscription, $order), $amount->minorUnits, 1, $amount->currency, OrderItemType::Chargeback)->toAttributes());

            $subscription->update([
                'status' => SubscriptionState::PastDue->value,
                'delinquent_since' => $subscription->delinquent_since ?? Carbon::now(),
            ]);

            return $charge;
        });

        Log::info('billing: a payer took back the payment of a period that is over, and it is collected again', [
            'subscription' => $subscription->getKey(),
            'order' => $order->id,
            'charge' => $charge->id,
        ]);

        Event::dispatch(new PaymentFailed((string) $subscription->owner_id, $amount, (string) $charge->id, ownerType: $subscription->owner_type));

        $this->collectNow($charge);
    }

    /**
     * Take back what {@see self::chargedBack()} did, once the bank reversed the chargeback and the payment stands again.
     *
     * A cycle the chargeback failed while its period ran stands paid by that payment again, with the credit it was paid
     * with spent on it again. Its subscription gets its regular next run, and leaves its arrears where nothing else keeps
     * it in them. A charge of its own that was not collected is closed as failed, because nothing is owed for it any more.
     * The order of a cycle whose subscription is gone only stands paid again. For a cycle `cancelNow()` waived, the money
     * is put right as for any reversal, and the subscription stays as `cancelNow()` left it.
     *
     * Where the cycle or the charge was collected again before the reversal, the period has been paid twice. The second
     * payment is refunded, up to the amount the reversal brought back: {@see RefundSecondPayment} asks the provider for it
     * once the transaction has committed, and {@see PeriodPaidTwice} names it. Credit the cycle spent the second time
     * goes back to the balance for what that refund leaves of the amount. The period stands paid by the payment the
     * reversal gave back. The second payment raised no invoice of its own, so its refund credits none. Every order is
     * left in a state that reads as done, so a reversal reported twice acts once.
     *
     * False while an attempt on the cycle or the charge is in flight, because its outcome decides what there is to take
     * back. Nothing is written then.
     */
    public function chargebackReversed(string $paymentReference, Money $amount, string $chargebackReference): bool
    {
        // A cycle as chargedBack() finds one: the order of a subscription that is gone keeps its period.
        $orders = Order::model()::query()
            ->where('provider', $this->provider)
            ->where(static fn (Builder $named): Builder => $named
                ->whereNotNull('subscription_id')
                ->orWhereNotNull('period_start'));

        // The cycle carries the chargeback while it stands, and its payment until the dunning collects it again.
        $cycle = (clone $orders)->whereIn('chargeback_reference', [$chargebackReference, $paymentReference])->orderByDesc('id')->first()
            ?? (clone $orders)->where('payment_reference', $paymentReference)->orderByDesc('id')->first();

        if (! $cycle instanceof Order || ! $amount->isPositive()) {
            return true;
        }

        $subscription = Subscription::model()::query()->find($cycle->subscription_id);

        if (! $subscription instanceof Subscription) {
            // Nobody is left to dun, and the order says again what happened to its money. A retry before the
            // subscription went may have left the order with another reference or with none.
            if ($cycle->status === OrderStatus::Failed) {
                $cycle->update([
                    'status' => OrderStatus::Paid,
                    'payment_reference' => $paymentReference,
                    'processed_at' => Carbon::now(),
                    'chargeback_reference' => null,
                ]);
            }

            return true;
        }

        $prefix = $this->chargebackReferenceOf($subscription);

        $charge = Order::model()::query()
            ->where('provider', $this->provider)
            ->whereIn('reference', [$prefix.$chargebackReference, $prefix.$paymentReference])
            ->first();

        if ($cycle->status === OrderStatus::Processing || ($charge instanceof Order && $charge->status === OrderStatus::Processing)) {
            return false;
        }

        // The money is put right below as for any reversal. The subscription stays as cancelNow() left it.
        if (WaivedOrders::covers($subscription, $cycle)) {
            Log::info('billing: a reversed chargeback of a canceled period leaves the subscription as it is', [
                'subscription' => $subscription->getKey(),
                'order' => $cycle->id,
            ]);
        }

        $refund = BillingConnection::connection()->transaction(fn (): ?RefundSecondPayment => $charge instanceof Order
            ? $this->reverseTheCharge($subscription, $cycle, $charge, $paymentReference, $amount, $chargebackReference)
            : $this->reverseTheCycle($subscription, $cycle, $paymentReference, $amount, $chargebackReference));

        if ($refund instanceof RefundSecondPayment) {
            Log::info('billing: a reversed chargeback left a period paid twice, and the second payment is refunded', [
                'subscription' => $subscription->getKey(),
                'payment' => $refund->paymentReference,
                'chargeback' => $chargebackReference,
            ]);

            Event::dispatch(new PeriodPaidTwice(
                (string) $subscription->owner_id,
                new Money($refund->amountMinor, $refund->currency),
                $refund->paymentReference,
                $paymentReference,
                $chargebackReference,
                $subscription->owner_type,
            ));

            Bus::dispatch($refund);
        }

        return true;
    }

    /**
     * The cycle of the period that runs, which the chargeback failed and the dunning may have collected again.
     */
    private function reverseTheCycle(Subscription $subscription, Order $cycle, string $paymentReference, Money $amount, string $chargebackReference): ?RefundSecondPayment
    {
        if ($cycle->status === OrderStatus::Failed) {
            $this->restoreTheCycle($subscription, $cycle, $paymentReference, $amount);

            return null;
        }

        // Collected again under a payment of its own, so the period is paid twice. The second payment goes back to the
        // payer, and the cycle stands paid by the payment the reversal gave back, where the invoice of the period is
        // charged again as for any reversed chargeback.
        if ($cycle->status === OrderStatus::Paid && $cycle->chargeback_reference !== null && $cycle->payment_reference !== $paymentReference) {
            $refund = $this->refundOfTheSecondPayment($subscription, $cycle, $amount, $chargebackReference);

            $this->returnTheCreditPaidTwice($subscription, $cycle, $amount, $refund);

            $cycle->update(['payment_reference' => $paymentReference, 'chargeback_reference' => null]);

            return $refund;
        }

        return null;
    }

    /**
     * Stand a cycle the chargeback failed paid by its payment again, with the credit it was paid with.
     *
     * The chargeback gave that credit back to the balance, so it is spent on the cycle again. Where the balance no longer
     * holds all of it, the cycle stands paid with what there is, and the log names the rest.
     */
    private function restoreTheCycle(Subscription $subscription, Order $cycle, string $paymentReference, Money $amount): void
    {
        $offset = $cycle->currency === $amount->currency ? $cycle->total_minor - $amount->minorUnits : 0;

        if ($offset > 0) {
            $spent = $this->spendCredit($this->ownerOf($subscription), $cycle, new Money($offset, $amount->currency));

            if ($spent->minorUnits < $offset) {
                Log::warning('billing: a reversed chargeback found less credit on the balance than its cycle was paid with', [
                    'subscription' => $subscription->getKey(),
                    'order' => $cycle->id,
                    'missing' => ($offset - $spent->minorUnits).' '.$amount->currency,
                ]);
            }
        }

        $cycle->update([
            'status' => OrderStatus::Paid,
            'payment_reference' => $paymentReference,
            'processed_at' => Carbon::now(),
            'chargeback_reference' => null,
        ]);

        $start = $subscription->current_period_start;

        if (WaivedOrders::covers($subscription, $cycle)
            || $subscription->status !== SubscriptionState::PastDue->value
            || ! $cycle->period_start instanceof CarbonInterface
            || ! $start instanceof CarbonInterface
            || ! $cycle->period_start->equalTo($start)) {
            return;
        }

        // The attempt the dunning planned has nothing left to collect, and the next run is the regular one.
        $subscription->update(['scheduled_processing_at' => $subscription->endInsideItsPeriod() ?? $subscription->current_period_end]);

        $this->endTheArrearsOfTheSubscription($subscription);
    }

    /**
     * A charge of its own for a period that is over, and the cycle the chargeback failed where it took back all of it.
     */
    private function reverseTheCharge(Subscription $subscription, Order $cycle, Order $charge, string $paymentReference, Money $amount, string $chargebackReference): ?RefundSecondPayment
    {
        $refund = null;

        if ($charge->status === OrderStatus::Open) {
            // Nothing is owed for it any more, and nothing collects a failed charge.
            $charge->update(['status' => OrderStatus::Failed, 'processed_at' => Carbon::now()]);
        } elseif ($charge->status === OrderStatus::Paid) {
            $refund = $this->refundOfTheSecondPayment($subscription, $charge, $amount, $chargebackReference);

            if ($refund instanceof RefundSecondPayment) {
                $charge->update(['status' => OrderStatus::Refunded]);
            }
        }

        if ($cycle->status === OrderStatus::Failed && $cycle->payment_reference === $paymentReference) {
            $cycle->update(['status' => OrderStatus::Paid, 'processed_at' => Carbon::now()]);
        }

        // A period cancelNow() ended says nothing about the arrears a new subscription in the row may have since.
        if (! WaivedOrders::covers($subscription, $cycle)) {
            $this->endTheArrearsOfTheSubscription($subscription);
        }

        return $refund;
    }

    /**
     * The refund of the payment that paid a period a second time, up to the amount the reversal brought back.
     */
    private function refundOfTheSecondPayment(Subscription $subscription, Order $order, Money $amount, string $chargebackReference): ?RefundSecondPayment
    {
        if ($order->currency !== $amount->currency) {
            Log::warning('billing: a reversed chargeback left a period paid twice, and its second payment cannot be refunded', [
                'order' => $order->id,
                'chargeback' => $chargebackReference,
            ]);

            return null;
        }

        $payment = $order->payment_reference;
        $minor = min($amount->minorUnits, $order->total_minor);

        // Credit alone paid the order, so it has no payment to refund, and the credit goes back instead.
        if ($payment === null || $minor <= 0) {
            return null;
        }

        return new RefundSecondPayment($this->provider, $payment, $minor, $order->currency, $chargebackReference, (string) $subscription->owner_id, $subscription->owner_type);
    }

    /**
     * Give back the credit a cycle collected again spent on its period, for the part of the amount the reversal brought
     * back that the refund of its second payment leaves. The credit line keeps what the period is still paid with.
     */
    private function returnTheCreditPaidTwice(Subscription $subscription, Order $cycle, Money $amount, ?RefundSecondPayment $refund): void
    {
        $line = $cycle->items()->where('type', OrderItemType::Credit)->first();
        $owner = $this->ownerOf($subscription);
        $spent = $line instanceof OrderItem ? abs($line->total_minor) : 0;
        $back = $cycle->currency === $amount->currency ? min($spent, $amount->minorUnits - ($refund->amountMinor ?? 0)) : 0;

        if (! $line instanceof OrderItem || ! $owner instanceof Model || $back <= 0) {
            return;
        }

        BillingConnection::connection()->transaction(function () use ($owner, $cycle, $line, $spent, $back): void {
            $this->credit->credit($owner, Money::of($back, $cycle->currency), CreditReason::ChargeOffsetReturned, CreditSource::for($cycle));

            // The line keeps the credit the period is still paid with, and goes where none is left.
            if ($back === $spent) {
                $line->delete();
            } else {
                $line->update(['unit_price_minor' => $back - $spent, 'total_minor' => $back - $spent]);
            }

            $cycle->update(['total_minor' => $cycle->total_minor + $back]);
        });
    }

    /**
     * End the arrears a collected chargeback opened, where nothing else keeps the subscription in them: no failed cycle
     * of its current period, and no other chargeback of it still to collect.
     */
    private function endTheArrearsOf(Order $chargeback): void
    {
        $reference = (string) $chargeback->reference;

        if (! str_starts_with($reference, Order::CHARGEBACK)) {
            return;
        }

        $id = strstr(substr($reference, strlen(Order::CHARGEBACK)), ':', true);
        $subscription = $id === false ? null : Subscription::model()::query()->find($id);

        if ($subscription instanceof Subscription) {
            $this->endTheArrearsOfTheSubscription($subscription);
        }
    }

    /**
     * End the arrears of a subscription where nothing keeps it in them: no failed cycle of its current period, and no
     * chargeback of it still to collect.
     */
    private function endTheArrearsOfTheSubscription(Subscription $subscription): void
    {
        if ($subscription->status !== SubscriptionState::PastDue->value) {
            return;
        }

        $owed = Order::model()::query()
            ->where('subscription_id', $subscription->getKey())
            ->where('period_start', $subscription->current_period_start)
            ->where('status', OrderStatus::Failed)
            ->exists()
            || Order::model()::query()
                ->where('provider', $this->provider)
                ->where('reference', 'like', $this->chargebackReferenceOf($subscription).'%')
                ->whereIn('status', [OrderStatus::Open, OrderStatus::Processing])
                ->get()
                // One that cancelNow() ended is not owed, though it may still be in flight.
                ->contains(static fn (Order $charge): bool => ! WaivedOrders::covers($subscription, $charge));

        if (! $owed) {
            $subscription->update(['status' => SubscriptionState::Active->value, ...self::ARREARS_CLEARED]);
        }
    }

    /**
     * The start of the reference every chargeback charge of this subscription carries: the prefix, the subscription's key
     * and a colon. chargedBack() writes it, and endTheArrearsOf() and chargebackReversed() look for the charges of the
     * subscription by it, so all three build it here. The key of a replaceable model is read as the scalar it is.
     */
    private function chargebackReferenceOf(Subscription $subscription): string
    {
        $key = $subscription->getKey();

        return Order::CHARGEBACK.(is_scalar($key) ? (string) $key : '').':';
    }

    /**
     * Release a claim that was abandoned, so the cycle can be billed again.
     *
     * The failure this exists for is silent by construction. `claimCycle()` refuses to touch an order that
     * is still `processing`, which is exactly right while a charge is in flight and exactly wrong once the
     * process making it has died: the cycle stays claimed, no tick reopens it, no webhook can arrive
     * because no payment was ever created, and the subscriber is never billed again. The only trace
     * is that nothing happens. Since the credit is now spent under the row lock before the charge, what
     * sits in that window is the customer's balance rather than one uncollected cycle.
     *
     * ## Why this is not a sweep
     *
     * Nothing here can prove the provider was never called. The engine writes the payment reference as soon
     * as the provider answers — in either direction — so its absence covers every case except the one that
     * matters: a process killed mid-call, which may have created a payment and recorded nothing. An
     * automatic retry hours later is past the idempotency window that would have collapsed it, so it would
     * take the money a second time; `billing:doctor` has always told operators as much in as many words,
     * and a sweep that acted anyway would be contradicting a shipped diagnostic.
     *
     * So the decision is an operator's, made after looking at the provider, and this method is what carries
     * it out. What it does not do is charge: it puts the order back in the state an ordinary refusal leaves
     * it in. For a cycle, the next tick reopens, reprices and collects it — through the same order, so the
     * idempotency key is the one the abandoned attempt used. A direct debit is announced first and drawn on
     * the day its notice allows. A charge of its own, such as a late fee or a charge on the mandate, is open
     * again. A run draws it on the day an unused notice of its debit allows, unless its ladder has run out, and
     * otherwise it waits for the owner's next paid cycle, or for the rungs of its ladder where no subscription of
     * the owner runs ({@see self::retryOpenCharges()}). Once that ladder has run out there, no run collects it, and it
     * waits for the next cycle the owner pays.
     *
     * A claim of a subscription ended with nothing more owed ({@see WaivedOrders}) is released and closed: its cycle
     * stays failed, and its charge of its own is failed rather than open again.
     *
     * No `PaymentFailed` is dispatched, and that is not an omission. Nothing failed on the customer's side;
     * telling them their payment was refused would be a false statement about their bank, and the dunning
     * ladder it starts is a sequence of increasingly severe emails about a charge that was never made.
     *
     * @return bool whether the claim was released; false when the order is not an abandoned claim
     */
    public function releaseAbandonedClaim(Order $order, ?CarbonInterface $now = null): bool
    {
        // One transaction around the read and the writes, not a lock followed by them. A `lockForUpdate`
        // outside a transaction is released the moment its own statement commits, so the row is free again
        // before the credit is returned — the lock would read as protection while protecting nothing, and
        // the window it appears to close is the one where the money is handed back twice.
        $released = BillingConnection::connection()->transaction(function () use ($order, $now): bool {
            // Re-READ under the lock, not re-checked on the instance handed in. This is the only place the
            // decision is made, and it returns money to a balance and reopens a billable cycle: an operator
            // reads a confirmation, thinks, and answers, and in that gap a webhook can land or a second
            // operator can act on the same row. Checking the caller's copy would decide from the row as it
            // looked before the pause.
            $locked = Order::model()::query()->lockForUpdate()->find($order->getKey());

            if (! $locked instanceof Order || ! $locked->isAbandonedClaim($now)) {
                return false;
            }

            $subscription = Subscription::model()::query()->find($locked->subscription_id);

            // A cycle can outlive its subscription. There is then nothing to bill again — but the credit is
            // still the customer's, and giving it back is most of the reason this exists. The owner comes
            // off the ORDER, which carries the same morph pair the deleted subscription did.
            $subscription instanceof Subscription
                ? $this->returnSpentCredit($subscription, $locked)
                : $this->returnSpentCreditTo($this->ownerFor($locked->owner_type, $locked->owner_id), $locked);

            // A late fee goes back to open rather than to failed: failed is where a cycle waits for its retry, and
            // a fee is retried by being open when the next cycle is paid, or on its ladder where no subscription runs. So
            // are the rest of a period charged for a change inside it, a chargeback collected again and a charge on the
            // mandate: as a failed order nothing would ever charge them.
            //
            // An abandoned charge of the fallback is due again as the fallback, so it is charged against the same
            // mandate under the same key. A provider remembers a key only for a while (an hour at Mollie), and a claim
            // is released only after six hours, so a payment the dead attempt may have created does not collapse onto
            // this one: it is a second payment, which is why the operator checks the provider before releasing. A card
            // is charged on the next tick, a direct debit is announced again first.
            if ($locked->isLateFee() || $locked->isLateInterest() || $locked->isProration() || $locked->isChargeback() || $locked->isChargeOnTheMandate()) {
                $this->leaveOpen($locked, 'claim_released');
            } else {
                $locked->update([
                    'status' => OrderStatus::Failed,
                    'processed_at' => Carbon::now(),
                    ...($locked->fallback_attempt === FallbackAttempt::Made ? ['fallback_attempt' => FallbackAttempt::Due] : []),
                ]);
            }

            return true;
        });

        if ($released) {
            // Logged after the commit rather than inside it: a line stating that a claim was released,
            // written by a transaction that then rolled back, is a record of something that did not happen.
            Log::warning('billing: an abandoned claim was released', [
                'order' => $order->getKey(),
            ]);
        }

        return $released;
    }

    /**
     * Charge what a change inside a period collected in advance adds to that period, as an order of its own.
     *
     * A move to a dearer tier or a seat added inside a paid period is owed for the rest of the period at once: the
     * period was paid at the old terms when it began, and the next one is paid at the new terms when it opens. The
     * order covers the time from the change to the period's end, spends the owner's credit first, and is charged
     * against the mandate once the change is committed, so no provider call is made inside a transaction and a change
     * that is rolled back leaves no charge behind.
     *
     * A charge the provider refuses, or one with no usable mandate, does not undo the change: the order stays open and
     * is collected after the owner's next paid cycle, as a late fee is, and where no subscription of the owner runs any
     * more it is tried again on the rungs of the dunning ladder. A bank debit still to be confirmed is settled or refused
     * by the webhook, which sends a refused one back to open the same way.
     *
     * `$planKey` names the tier the charge is for, and is kept on its line as `metadata.plan_key`.
     */
    public function chargeTheRestOfThePeriod(Subscription $subscription, Money $amount, string $description, CarbonInterface $from, ?string $planKey = null): void
    {
        $start = $subscription->current_period_start;
        $end = $subscription->current_period_end;

        if (! $amount->isPositive() || ! $start instanceof Carbon || ! $end instanceof Carbon) {
            return;
        }

        // A second after the period began at the earliest: the period's own order holds its start on the claim key.
        $since = Carbon::instance($from)->max($start->copy()->addSecond());

        $order = BillingConnection::connection()->transaction(function () use ($subscription, $amount, $description, $since, $end, $planKey): Order {
            $order = Order::model()::query()->create([
                'owner_type' => $subscription->owner_type,
                'owner_id' => $subscription->owner_id,
                'provider' => $this->provider,
                'subscription_id' => $subscription->getKey(),
                'total_minor' => $amount->minorUnits,
                'currency' => $amount->currency,
                'status' => OrderStatus::Open,
                'period_start' => $since,
                'period_end' => $end,
            ]);

            $order->items()->create(new OrderItemDraft($description, $amount->minorUnits, 1, $amount->currency, OrderItemType::Proration, $planKey === null ? [] : ['plan_key' => $planKey])->toAttributes());

            return $order;
        });

        if ($this->spendCredit($this->ownerOf($subscription), $order, $amount)->equals($amount)) {
            $this->closeChargeOfItsOwn($order, null);

            return;
        }

        BillingConnection::connection()->afterCommit(function () use ($order): void {
            $this->collectNow($order);
        });
    }

    /**
     * Charge an owner once for lines the application sets, as an order of its own against their default mandate.
     *
     * The order carries the lines as given, the period they supplied where the call names one, and the application's
     * reference behind the owner's, in the unique column a late fee keeps its dunning reference in, so two owners'
     * references never meet. The same reference again loses the insert and is answered with the order the first call
     * wrote, which also decides a race between two calls that both find nothing, as it does for a late fee.
     *
     * Collected as the rest of a period is: the owner's credit first, then the default mandate once the order is
     * committed, announced first where that mandate draws a direct debit. Inside a transaction the charge therefore
     * waits for the commit, and a rollback leaves nothing charged. A refusal or a missing mandate leaves the order
     * open, it is collected after the owner's next paid cycle, and nobody is dunned for it. Where no subscription of the
     * owner runs, it is tried again on the rungs of the dunning ladder, and {@see ChargeLeftOpen} says once the last one
     * has passed.
     *
     * Every line keeps what it supplies in its metadata, which is what the document of the order is taxed as.
     *
     * @param  list<OrderItemDraft>  $lines
     */
    public function chargeOnTheMandate(Model $owner, array $lines, string $reference, TaxArchetype $supplies, ?DateTimeInterface $from = null, ?DateTimeInterface $until = null): MandateCharge
    {
        $ownerKey = $owner->getKey();

        if (! is_int($ownerKey) && ! is_string($ownerKey)) {
            throw new InvalidArgumentException('Charge an owner that has been saved: the order names it by its key.');
        }

        if ($lines === []) {
            throw new InvalidArgumentException('Name at least one line to charge.');
        }

        // Days rather than moments, read as the caller wrote them: a document states the period of a supply in days,
        // and midnight in the caller's time zone is the evening before in UTC, which would date it a day early. Each
        // is kept as its midnight in the books, so the document counts it as the same day.
        $books = new BooksZone($this->config);
        $start = $from instanceof DateTimeInterface ? Carbon::instance($books->midnightOf($from)) : null;
        $end = $until instanceof DateTimeInterface ? Carbon::instance($books->midnightOf($until)) : null;

        if ((! $start instanceof Carbon) !== (! $end instanceof Carbon) || ($start instanceof Carbon && $end instanceof Carbon && $end->lessThanOrEqualTo($start))) {
            throw new InvalidArgumentException('Name the period a charge supplied by both ends, the end after the start, or by neither.');
        }

        $currency = $lines[0]->currency;
        $total = 0;

        foreach ($lines as $line) {
            if ($line->currency !== $currency) {
                throw new InvalidArgumentException(sprintf('Every line of a charge is in one currency, and %s is not %s.', $line->currency, $currency));
            }

            if ($line->type === OrderItemType::Credit) {
                throw new InvalidArgumentException("A charge spends the owner's credit itself, so none of its lines is a credit line.");
            }

            $total += $line->totalMinor();
        }

        // Nothing owed is nothing to charge: no order, and so no document.
        if ($total <= 0) {
            return new MandateCharge(null);
        }

        $ownerType = $owner->getMorphClass();
        $key = Order::CHARGE_ON_THE_MANDATE.$ownerType.':'.$ownerKey.':'.$reference;

        if (strlen($key) > 255) {
            throw new InvalidArgumentException(sprintf('A reference takes at most 255 characters together with its owner, and this one takes %d.', strlen($key)));
        }

        $amount = Money::of($total, $currency);

        try {
            $order = BillingConnection::connection()->transaction(function () use ($ownerType, $ownerKey, $lines, $supplies, $start, $end, $key, $amount): Order {
                $order = Order::model()::query()->create([
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerKey,
                    'provider' => $this->provider,
                    'total_minor' => $amount->minorUnits,
                    'currency' => $amount->currency,
                    'status' => OrderStatus::Open,
                    'period_start' => $start,
                    'period_end' => $end,
                    'reference' => $key,
                ]);

                foreach ($lines as $line) {
                    $order->items()->create([...$line->toAttributes(), 'metadata' => [...$line->metadata, OrderItem::TAX_ARCHETYPE => $supplies->value]]);
                }

                return $order;
            });
        } catch (UniqueConstraintViolationException) {
            // The reference was charged before, or by a call that got there first: the order it wrote is the answer.
            return new MandateCharge(Order::model()::query()->where('reference', $key)->sole());
        }

        if ($this->spendCredit($owner, $order, $amount)->equals($amount)) {
            $this->closeChargeOfItsOwn($order, null);

            return new MandateCharge($order);
        }

        $failure = null;

        BillingConnection::connection()->afterCommit(function () use ($order, &$failure): void {
            $failure = $this->collectNow($order);
        });

        return new MandateCharge($order, $failure);
    }

    /**
     * What a cycle on another tier charges for its recurring lines over one of its periods, or null where the cycle
     * prices a tier by its plan price alone.
     *
     * The subscription is moved to the tier in memory and drafted as its next cycle is: its own lines priced by their
     * resolvers, which read the tier from it, or else the tier's plan line for its seats, and then the configured steps.
     * What counts is the subscription and usage lines among them, before any credit or allowance. A coupon counts where
     * `$afterCoupon` asks for it: its share of the lines is then taken off as the cycle would take it, priced without
     * counting the cycle. Null where the subscription carries no lines of its own and no step is configured, because the
     * cycle then bills the plan price, and the catalog already answers for that.
     *
     * Read for a change of tier inside a period collected in advance ({@see RestOfPeriod::forTierChange()}), which asks
     * for the coupon where one ran in the period.
     */
    public function tierCharge(Subscription $subscription, string $tierKey, Money $plan, bool $afterCoupon = false): ?Money
    {
        $moved = clone $subscription;
        $moved->tier_key = $tierKey;
        $drafts = $this->linesOf($moved);
        $chain = $this->preprocessors instanceof OrderItemPreprocessorChain && ! $this->preprocessors->isEmpty() ? $this->preprocessors : null;

        if ($drafts === [] && ! $chain instanceof OrderItemPreprocessorChain) {
            return null;
        }

        if ($drafts === []) {
            $drafts = [$this->planDraft($moved, $plan->minorUnits, $subscription->seat_quantity ?? 1, $plan->currency)];
        }

        $drafts = $chain instanceof OrderItemPreprocessorChain ? $chain->handle($drafts, $moved) : $drafts;

        if ($afterCoupon) {
            $drafts = $this->discounted($moved, $drafts, false, $this->rateOfTheCycle($moved, $drafts));
        }

        $total = 0;

        foreach ($drafts as $draft) {
            $counts = in_array($draft->type, [OrderItemType::Subscription, OrderItemType::Usage], true)
                || ($draft->type === OrderItemType::Discount && is_string($draft->metadata['coupon'] ?? null));
            $total += $counts ? $draft->totalMinor() : 0;
        }

        return Money::of($total, $plan->currency);
    }

    /**
     * The lines this cycle carries, after any configured step has had them.
     *
     * The plan line is always first and always present — a cycle with no plan line is not a cycle — and a
     * step is free to add to it, reprice it, or remove it entirely if the application bills purely on
     * consumption.
     *
     * `$count` is false for a preview: the coupon is then priced and its cycle not counted.
     *
     * @return list<OrderItemDraft>
     */
    private function assembleDrafts(Subscription $subscription, Money $plan, bool $count): array
    {
        $drafts = $this->linesOf($subscription);

        if ($drafts === []) {
            $drafts = [$this->planLine($subscription, $plan)];
        }

        if ($this->preprocessors instanceof OrderItemPreprocessorChain) {
            $drafts = $this->preprocessors->handle($drafts, $subscription);
        }

        if ($this->periodWasCoveredByATrial($subscription)) {
            $drafts = $this->planWaived($drafts);
        }

        // After the chain, so a discount applies to everything the cycle actually carries — a metered
        // line a step added included. Before the credit offset, which happens against the total: credit
        // is payment already belonging to the customer, and spending it on an amount the discount was
        // about to remove would take money for something never owed.
        //
        // The waiver sits between the two on purpose. After the chain, because the free trial is a
        // promise the plan screen prints and a step that knows nothing about trials must not be able to
        // reprice it back. Before the discount, because a coupon whose gross has been waived to zero is
        // then refused by the applier's own positive-gross guard — so a customer does not spend one of
        // their discounted cycles on a cycle nobody charged them for.
        //
        // A discount allowance comes after the coupon, so the coupon takes its share of the full price and the allowance
        // only what is left, and before tax like the coupon, because it lowers the price of the supply as well. Both take
        // the rate of the cycle where they are meant before tax, decided once for the two.
        $rate = $this->rateOfTheCycle($subscription, $drafts);

        return $this->allowanced($subscription, $this->discounted($subscription, $drafts, $count, $rate), $rate);
    }

    /**
     * The rate the cycle is taxed at, in basis points, decided once and only when a discount meant before tax asks for it.
     *
     * Deciding it reads the place, the buyer's standing tax ID and the distance-sale threshold, and most cycles carry no
     * such discount, so the question waits until a coupon or an allowance asks it. It is decided on the lines as they
     * stand before any discount, at the moment of the run, which stands in for the day the payment arrives.
     *
     * @param  list<OrderItemDraft>  $drafts
     * @return Closure(): ?int
     */
    private function rateOfTheCycle(Subscription $subscription, array $drafts): Closure
    {
        $decided = false;
        $rate = null;

        return function () use ($subscription, $drafts, &$decided, &$rate): ?int {
            if (! $decided) {
                $decided = true;
                $currency = $drafts === [] ? null : $drafts[0]->currency;
                $rate = $currency === null || ! $this->taxBasis instanceof OrderTaxBasis
                    ? null
                    : $this->taxBasis->rateOfCycle($subscription, $this->totalOf($drafts, $currency), CarbonImmutable::now());
            }

            return $rate;
        };
    }

    /**
     * The same lines with the owner's discount allowances taken off what they come to.
     *
     * Priced the same way for a preview and for the run, and written nowhere: the claim records what the cycle took once
     * it holds the order ({@see self::claimCycle()}).
     *
     * @param  list<OrderItemDraft>  $drafts
     * @param  Closure(): ?int  $rate
     * @return list<OrderItemDraft>
     */
    private function allowanced(Subscription $subscription, array $drafts, Closure $rate): array
    {
        $owner = $this->ownerOf($subscription);

        if (! $this->allowances instanceof DiscountAllowances || ! $owner instanceof Model) {
            return $drafts;
        }

        return $this->allowances->apply($drafts, $owner, $this->orderOfTheCycle($subscription), $rate);
    }

    /** The order already claimed for the cycle the subscription is in, the one a retry reopens, if there is one. */
    private function orderOfTheCycle(Subscription $subscription): ?int
    {
        $order = Order::model()::query()
            ->where('subscription_id', $subscription->getKey())
            ->where('period_start', $subscription->current_period_start)
            ->value('id');

        return is_numeric($order) ? (int) $order : null;
    }

    /**
     * The plan line of the cycle: the tier price for the days provided, times the seats where the subscription
     * bills seats.
     *
     * Without seats it is one unit for the days the subscription ran ({@see self::planForTheDaysProvided()}).
     * With one seat count for the whole period it is that count at the tier price, one line a customer can read as
     * quantity and unit price. After a change inside the period, or when a cancellation ends it early, each
     * quantity is billed for the days it held ({@see Subscription::seatDaysUntil()}), and the line names the
     * seat-days, because no single seat count describes such a period.
     *
     * The tier is priced the same way. The line is priced at the tier in force when the period closes, and a tier
     * held earlier in the period adds the difference its own price makes for the days it held
     * ({@see Subscription::accrueTierChange()}), so each tier is billed for its days.
     */
    private function planLine(Subscription $subscription, Money $plan): OrderItemDraft
    {
        $seats = $subscription->seat_quantity;
        $start = $subscription->current_period_start;
        $periodEnd = $subscription->current_period_end;

        if ($seats === null || ! $start instanceof Carbon || ! $periodEnd instanceof Carbon) {
            $provided = $this->planForTheDaysProvided($subscription, $plan);
            $billed = max(0, $provided->minorUnits + $this->tierAdjustment($subscription));

            return $this->planDraft($subscription, $billed, $seats ?? 1, $provided->currency);
        }

        $days = (int) round($start->diffInDays($periodEnd));
        $seatDays = $subscription->seatDaysUntil($subscription->endInsideItsPeriod() ?? $periodEnd);

        if ($days < 2) {
            return $this->planDraft($subscription, $plan->minorUnits, $seats, $plan->currency);
        }

        // One quantity for the whole period is a quantity. Seat-days that merely divide by the period are not:
        // two seats and then five can add up to four seats' worth, and no invoice should claim four seats.
        if ($subscription->seat_days_accrued === 0 && $seatDays === $seats * $days && $subscription->tier_adjustment_accrued === 0) {
            return $this->planDraft($subscription, $plan->minorUnits, $seats, $plan->currency);
        }

        // The earlier tiers' difference is added before the division, so the period is rounded once. allocate() gives
        // the odd minor unit to the first share, the same way the prorated refund decides it.
        $value = max(0, $plan->minorUnits * $seatDays + $subscription->tier_adjustment_accrued);
        [$billed] = Money::of($value, $plan->currency)->allocate(1, $days - 1);

        return $this->planDraft($subscription, $billed->minorUnits, 1, $plan->currency, $seatDays);
    }

    /** A plan line for the tier of the subscription, which keeps the key of that tier beside its text. */
    private function planDraft(Subscription $subscription, int $minorUnits, int $quantity, string $currency, ?int $seatDays = null): OrderItemDraft
    {
        $tier = $subscription->tier_key;

        return new OrderItemDraft(
            $this->planText($subscription, $seatDays),
            $minorUnits,
            $quantity,
            $currency,
            OrderItemType::Subscription,
            $tier === null ? [] : ['plan_key' => $tier],
        );
    }

    /** What a plan line says: the name of the tier, and the seat-days where no single seat count describes the period. */
    private function planText(Subscription $subscription, ?int $seatDays): string
    {
        $tier = $subscription->tier_key;

        if (! $this->descriptions instanceof LineDescriptions) {
            $name = $tier ?? 'subscription';

            return $seatDays === null ? $name : "{$name} ({$seatDays} seat-days)";
        }

        $locale = LineDescriptions::languageFor($this->ownerOf($subscription));
        $name = $this->descriptions->forPlan($tier, $locale);

        return $seatDays === null ? $name : $this->descriptions->forSeatDays($name, $seatDays, $locale);
    }

    /** What the charge for a payment taken back says, with the period the cycle paid where its order names one. */
    private function takenBackText(Subscription $subscription, Order $cycle): string
    {
        if (! $this->descriptions instanceof LineDescriptions) {
            $books = new BooksZone($this->config);
            $from = $cycle->period_start === null ? '?' : $books->dayOf($cycle->period_start)->toDateString();
            $to = $cycle->period_end === null ? '?' : $books->dayOf($cycle->period_end)->toDateString();

            return "Payment taken back for the period from {$from} to {$to}";
        }

        return $this->descriptions->forPaymentTakenBack($cycle->period_start, $cycle->period_end, LineDescriptions::languageFor($this->ownerOf($subscription)));
    }

    /**
     * What the tiers held earlier in the period add to the plan charge of a subscription without seats, in minor units.
     *
     * The accrued difference divided by the period's days. A period shorter than two days has no whole day an
     * earlier tier could have held apart from the one it is billed for, and adds nothing, as it splits nothing
     * for seats either.
     */
    private function tierAdjustment(Subscription $subscription): int
    {
        $start = $subscription->current_period_start;
        $periodEnd = $subscription->current_period_end;

        if ($subscription->tier_adjustment_accrued === 0 || ! $start instanceof Carbon || ! $periodEnd instanceof Carbon) {
            return 0;
        }

        $days = (int) round($start->diffInDays($periodEnd));

        return $days < 2 ? 0 : (int) round($subscription->tier_adjustment_accrued / $days);
    }

    /**
     * Whether the days this cycle is about to close were inside the customer's free trial.
     *
     * The engine bills in arrears — an order names the period it closes, and the payment at checkout is a
     * verification amount rather than the plan price — so the cycle that closes a trial named the trial's
     * own days and charged the full plan for them. Measured over two ticks of a fourteen-day trial: 1900
     * for `[2026-08-18 .. 2026-09-01]`, then 1900 again for the month after. The trial did not merely fail
     * to be free; it pulled the first payment forward by its own length, so taking the offer cost more
     * than declining it, against a screen shipping "Includes a :days-day free trial." in seven languages.
     *
     * Collected in advance, the free period is never charged: the run at its end opens the first paid period,
     * so this answers the opening question there, whether the period in progress still needs a payment.
     *
     * Read off the period, never off the presence of a trial date. `trial_ends_at` outlives the trial
     * deliberately — `StartSubscriptionOnMandate` preserves it as the evidence that this owner has already
     * had their one — so a waiver keyed on the column would make every cycle of every returning customer
     * free, forever.
     */
    private function periodWasCoveredByATrial(Subscription $subscription): bool
    {
        $trialEnd = $subscription->trial_ends_at;
        $periodEnd = $subscription->current_period_end;

        return $trialEnd !== null
            && $periodEnd !== null
            && $periodEnd->lessThanOrEqualTo($trialEnd);
    }

    /**
     * The same lines with the recurring plan priced at zero.
     *
     * Zeroed rather than removed, and scoped to the one type the enum already defines as "a recurring plan
     * charge for the cycle". Removing it would leave a free period with no lines at all — a numbered
     * document that says nothing about what the days were free of — and would silently drop the plan for a
     * consumer whose `CycleItemPricer` expresses it as several lines instead of one.
     *
     * Metered consumption and add-ons are not the plan and stay billable: a free trial is an offer about
     * the recurring charge, and usage an application priced for those days is something that happened.
     *
     * @param  list<OrderItemDraft>  $drafts
     * @return list<OrderItemDraft>
     */
    private function planWaived(array $drafts): array
    {
        $waived = [];

        // A loop with an `if` rather than the obvious `array_map` with a ternary, and the reason is the
        // coverage floor rather than taste: the else-branch of a ternary spread over several lines is
        // never marked as executed, so a file holding one cannot reach 100% however many cases are
        // written for it.
        foreach ($drafts as $draft) {
            if ($draft->type !== OrderItemType::Subscription) {
                $waived[] = $draft;

                continue;
            }

            $waived[] = new OrderItemDraft(
                $draft->description,
                0,
                $draft->quantity,
                $draft->currency,
                $draft->type,
                $draft->metadata,
            );
        }

        return $waived;
    }

    /**
     * The same lines with a redeemed coupon's discount line appended, if one applies.
     *
     * The cycle's own start is the period key. A coupon counts cycles, and the cycle is exactly what that
     * timestamp identifies — the same value the order claim is unique on, so the two cannot disagree
     * about which cycle this is.
     *
     * @param  list<OrderItemDraft>  $drafts
     * @param  Closure(): ?int  $rate
     * @return list<OrderItemDraft>
     */
    private function discounted(Subscription $subscription, array $drafts, bool $count, Closure $rate): array
    {
        $start = $subscription->current_period_start;

        if (! $this->coupons instanceof CycleCouponApplier || $start === null) {
            return $drafts;
        }

        $owner = $this->ownerOf($subscription);

        if (! $owner instanceof Model) {
            return $drafts;
        }

        if ($count) {
            return $this->coupons->apply($drafts, $subscription, $owner, $start->toDateString(), $rate);
        }

        return $this->coupons->preview($drafts, $subscription, $owner, $start->toDateString(), $rate);
    }

    /**
     * The subscription's own lines, priced by the resolver that was already bound for them.
     *
     * Empty for a subscription that carries none, which is the ordinary case and the one that keeps
     * billing the tier price. A subscription that has lines is billed from them, because a tier price
     * cannot express three lines and would silently bill as though there were one.
     *
     * @return list<OrderItemDraft>
     */
    private function linesOf(Subscription $subscription): array
    {
        if (! $this->pricer instanceof CycleItemPricer) {
            return [];
        }

        $owner = $this->ownerOf($subscription);

        return $owner instanceof Model ? $this->pricer->drafts($subscription, $owner) : [];
    }

    /**
     * What the order comes to, summed from its lines rather than carried alongside them.
     *
     * Floored at zero because a chain can legitimately produce a negative sum — a discount larger than the
     * plan, a credit line — and a negative order total is not a refund: it is a charge the provider would
     * refuse and an amount the invoice cannot state. Zero routes into the path that already handles a
     * fully covered cycle, which books it as collected without calling the provider at all.
     *
     * @param  list<OrderItemDraft>  $drafts
     */
    private function totalOf(array $drafts, string $currency): Money
    {
        $sum = 0;

        foreach ($drafts as $draft) {
            $sum += $draft->totalMinor();
        }

        return Money::of(max(0, $sum), $currency);
    }

    /**
     * Claim this cycle by creating its order, or return null when somebody already has it.
     *
     * The unique constraint is what makes the claim atomic, so a concurrent tick loses the insert rather
     * than racing on a read. An order that already exists and is not still open belongs to a completed
     * attempt and is left alone.
     *
     * The subscription is read first, under a lock held until the claim commits. Where it no longer reads as it did when
     * the cycle was priced ({@see self::stillAsPriced()}), nothing is created or reopened.
     *
     * @param  list<OrderItemDraft>  $drafts
     */
    private function claimCycle(Subscription $subscription, Money $amount, array $drafts, Carbon $moment): ?Order
    {
        return BillingConnection::connection()->transaction(function () use ($subscription, $amount, $drafts, $moment): ?Order {
            if (! $this->stillAsPriced($subscription, $moment, lock: true)) {
                return null;
            }

            $existing = Order::model()::query()
                ->where('subscription_id', $subscription->getKey())
                ->where('period_start', $subscription->current_period_start)
                ->first();

            // A discount allowance was priced from what was left of it before this transaction. Another run may have
            // taken some of it since, so the claim stands only if what the lines take is still there, read under a lock
            // that holds until the uses below are written. Otherwise the next run prices the cycle again.
            if ($this->allowances instanceof DiscountAllowances && ! $this->allowances->stillCovers($drafts, $existing?->id)) {
                return null;
            }

            if ($existing instanceof Order) {
                // A failed order for this cycle is the dunning retry, not a completed attempt: the money
                // was never collected, so the cycle is reopened rather than left alone. Anything else —
                // paid, or still processing — belongs to an attempt that is not ours to touch.
                if ($existing->status !== OrderStatus::Failed) {
                    return null;
                }

                // Taken from `failed` by one run only. Two overlapping runs both read the failed order, and an
                // unconditional reopen let both of them charge the cycle and book its credit twice; the status in
                // the statement makes the database decide, as the unique key decides a first attempt.
                $claimed = Order::model()::query()
                    ->whereKey($existing->getKey())
                    ->where('status', OrderStatus::Failed)
                    ->update(['status' => OrderStatus::Processing]);

                if ($claimed !== 1) {
                    return null;
                }

                // Repriced, not merely reopened. `processCycle()` reassembles the drafts and re-totals
                // them on every tick, and the charge that follows uses that figure — so a cycle whose
                // price moved during the dunning window (a late usage flush landing in the still-open
                // period, a coupon whose `expires_at` passed, seats changed while the customer was
                // past due) would have been charged one amount over an order still stating the first
                // attempt's. `OrderInvoiceIssuer` copies the ORDER, so that is a numbered, immutable
                // tax document for a sum nobody was charged, and a booking batch off by the difference.
                //
                // The lines are replaced rather than added to: the previous attempt's items include any
                // credit line it booked, and keeping them would describe a cycle nobody priced.
                //
                // The payment reference goes as well, because it belongs to the attempt that failed. A claim
                // that kept it would never count as abandoned if this attempt dies before the provider answers.
                //
                // The end of the period is written again with the amount. A subscription canceled to a moment
                // inside its period since the first attempt is charged for the days up to it, and the document
                // names those days and no others.
                $existing->update([
                    'status' => OrderStatus::Processing,
                    'processed_at' => null,
                    'payment_reference' => null,
                    'total_minor' => $amount->minorUnits,
                    'currency' => $amount->currency,
                    'period_end' => $subscription->endInsideItsPeriod() ?? $subscription->current_period_end,
                ]);

                $existing->items()->delete();

                foreach ($drafts as $draft) {
                    $existing->items()->create($draft->toAttributes());
                }

                $this->allowances?->record($existing, $drafts);

                return $existing;
            }

            $order = Order::model()::query()->create([
                'owner_type' => $subscription->owner_type,
                'owner_id' => $subscription->owner_id,
                'provider' => $this->provider,
                'subscription_id' => $subscription->getKey(),
                'total_minor' => $amount->minorUnits,
                'currency' => $amount->currency,
                'status' => OrderStatus::Processing,
                'period_start' => $subscription->current_period_start,
                // The period the order closes, which ends early when the subscription was canceled to a
                // moment inside it: the document names the days it bills and no others.
                'period_end' => $subscription->endInsideItsPeriod() ?? $subscription->current_period_end,
            ]);

            foreach ($drafts as $draft) {
                $order->items()->create($draft->toAttributes());
            }

            $this->allowances?->record($order, $drafts);

            return $order;
        }, LockedRow::ATTEMPTS);
    }

    /**
     * Whether the row still reads as the subscription in hand did when it was read and priced, and is still one a run
     * collects.
     *
     * Pricing runs the application's own steps and can take a while. `cancelNow()`, a plan change or a new contract on
     * the same row in the meantime leaves what was priced out of date, so nothing is claimed for it, and where the row
     * is still collected, the next run prices it again. Collected in advance, this run has already moved the next run to
     * the end of the period it opened, so that period is made due again, unless an order holds it already. A cycle left
     * out this way is logged.
     */
    private function stillAsPriced(Subscription $subscription, CarbonInterface $moment, bool $lock = false): bool
    {
        $query = Subscription::model()::query()->whereKey($subscription->getKey());
        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        // The original values, not the current ones: a step may change the model it is handed without saving it.
        if ($row instanceof Subscription && in_array($row->status, Subscription::COLLECTED_STATES, true)
            && array_all(self::PRICED_FROM, fn (string $column): bool => $this->readsAs($subscription->getOriginal($column), $row->getAttribute($column)))) {
            return true;
        }

        $scheduled = $subscription->scheduled_processing_at;

        if ($row instanceof Subscription && $scheduled?->greaterThan($moment) === true && $this->readsAs($scheduled, $row->scheduled_processing_at)
            && $this->orderOfTheCycle($row) === null) {
            // Read without a lock, the row may have been ended or planned anew since, and is then left as it is.
            $this->planTheNextRun($row, $moment, $scheduled);
        }

        Log::info('billing: a due cycle is skipped, because its subscription no longer reads as it did when the cycle was priced', [
            'subscription' => $subscription->getKey(),
        ]);

        return false;
    }

    /**
     * Plan the next run of a subscription at this moment, only while its row is still one a run collects, so that one
     * ended since it was read, with `cancelNow()` for one, gets no next run. Given the run the row held when it was read,
     * it has to hold that one still. The model in hand takes the moment where the row did.
     */
    private function planTheNextRun(Subscription $subscription, CarbonInterface $at, ?CarbonInterface $held = null): void
    {
        $query = Subscription::model()::query()
            ->whereKey($subscription->getKey())
            ->whereIn('status', Subscription::COLLECTED_STATES);

        if ($held instanceof CarbonInterface) {
            $query->where('scheduled_processing_at', $subscription->fromDateTime($held->copy()->utc()));
        }

        $utc = $at->copy()->utc();

        if ($query->update(['scheduled_processing_at' => $subscription->fromDateTime($utc)]) === 1) {
            $subscription->setAttribute('scheduled_processing_at', $utc);
            $subscription->syncOriginalAttribute('scheduled_processing_at');
        }
    }

    /**
     * Whether two values of a column are the same: two moments by their second, anything else exactly.
     *
     * @param  mixed  $held  a column as the subscription in hand read it, of whatever type its cast gives it
     * @param  mixed  $read  the same column as the row reads now
     */
    private function readsAs(mixed $held, mixed $read): bool
    {
        if ($held instanceof DateTimeInterface && $read instanceof DateTimeInterface) {
            return $held->getTimestamp() === $read->getTimestamp();
        }

        return $held === $read;
    }

    /**
     * Spend what this cycle can of the owner's credit, say so on the order, and answer what moved.
     *
     * Before the charge, deliberately, and that is a reversal of the shape this replaces. That one decided
     * a figure here and debited it after the provider answered — which fixed a refused charge eating the
     * balance, and opened a wider hole in its place. Between the decision and the debit sat an outbound
     * HTTP call, seconds on a good day and a full timeout on the day it matters, and the balance was read
     * without a lock at one end and applied without a re-check at the other.
     *
     * Two cycles for the same owner — two local drivers, or one `billing:run` overlapping itself,
     * which this engine's own docblock calls ordinary — then both read the same balance while the other was
     * inside its charge, and both spent it. The balance goes negative, and negative is a one-way street:
     * every later cycle reads a non-positive figure and skips the offset, so nothing ever collects it back.
     * Two ledger entries, each reading like a correct offset, and the seller permanently out the smaller.
     *
     * So the read, the cap and the debit are one movement under the balance row's lock
     * ({@see CreditLedger::spendUpTo()}), and what makes spending first safe is that a refusal returns it
     * ({@see SpentCredit}).
     *
     * ## What this trade costs, stated rather than hidden
     *
     * A worker that dies between this commit and the provider's answer leaves the order `processing` with
     * the credit already spent, and `claimCycle()` will not reopen a processing order — deliberately, so a
     * concurrent tick cannot charge the same cycle twice. That cycle is then never collected and the credit
     * sits against it.
     *
     * The window is not new: an order stranded `processing` by a crash was already unreachable, and the
     * previous shape lost the charge instead of the credit. What is new is that the credit is inside it.
     * It is the smaller exposure of the two — it needs a crash in a seconds-wide window, where the race it
     * replaces needed only two ordinary cycles overlapping — and the order carries the credit line, so an
     * operator can see exactly what happened rather than inferring it from a balance.
     *
     * ## It is closed now, and the shape of the answer is the interesting part
     *
     * {@see self::releaseAbandonedClaim()} returns the credit and puts the cycle back on the billing path,
     * and `billing:release-claim` is where an operator invokes it. It is not a sweep, and the reason is the
     * question of what a recovered order does about a charge that may yet
     * land. Nothing in this process can answer it: the payment reference is written the moment the provider
     * replies, so its absence covers every case except a worker killed mid-call, which may have created a
     * payment and recorded nothing. A prompt retry would collapse onto that payment through the idempotency
     * key; a retry late enough to tell a dead claim from a live one has outlived the key. Between racing a
     * live charge and taking the money twice there is no threshold a sweep could pick, so the decision
     * belongs to whoever can look at the provider.
     *
     * What that leaves inside this window is unchanged in kind and much shorter in practice: until somebody
     * releases the claim, the credit sits against an uncollected cycle — visible as the credit line on the
     * order, and reported by `billing:doctor` from six hours on.
     */
    private function spendCredit(?Model $owner, Order $order, Money $amount): Money
    {
        // The pair, not either half: a spend is only ever positive when an owner was found to read a
        // balance off, so this is one condition asked once rather than two guards of which the second can
        // never fire on its own. A cycle that costs nothing has nothing to offset either, and asking for
        // it was what stranded the order: CreditLedger refuses a non-positive debit, deliberately, so that
        // a caller cannot smuggle a credit through it.
        if (! $owner instanceof Model || ! $amount->isPositive()) {
            return Money::of(0, $amount->currency);
        }

        return BillingConnection::connection()->transaction(function () use ($owner, $order, $amount): Money {
            $spend = $this->credit->spendUpTo($owner, $amount, CreditReason::ChargeOffset, CreditSource::for($order));

            if (! $spend->isPositive()) {
                return $spend;
            }

            // What this spend consumed, and the § 17 correction it owes for the part nobody paid for.
            //
            // The entry is read back rather than returned, and it is exact only here: `spendUpTo` took the
            // balance row under `lockForUpdate`, and its transaction is nested inside this one — so that is
            // a savepoint, the lock belongs to this transaction, and no second movement can have landed on
            // this balance in between. Outside this block the newest entry of a balance is a guess.
            //
            // The provider lane is deliberately not here, for the reason IssueLocalCreditNote states
            // about refunds: a provider that issues its own documents also announces its own corrections,
            // while an invoice this package raised has nobody to announce anything. A ProviderInvoiceOffset
            // spends the same kind of balance and is the provider's document to correct.
            $offset = CreditLedgerEntry::model()::query()
                ->where('owner_type', $owner->getMorphClass())
                ->where('owner_id', $owner->getKey())
                ->where('currency', $spend->currency)
                ->orderByDesc('id')
                ->first();

            if ($offset instanceof CreditLedgerEntry) {
                $this->prorationCorrections?->issueFor($offset);
            }

            $order->items()->create([
                'description' => $this->descriptions?->forCredit(LineDescriptions::languageFor($owner)) ?? 'Credit applied',
                'unit_price_minor' => -$spend->minorUnits,
                'quantity' => 1,
                'total_minor' => -$spend->minorUnits,
                'currency' => $spend->currency,
                'type' => OrderItemType::Credit,
            ]);

            // The header moves with the line, in the same transaction. It was written when the cycle was
            // claimed and the line added afterwards, so a partly credited cycle stated one number over
            // lines that added to another — and the invoice raised from that order copies the header. A
            // numbered tax document then tells the customer the full amount was paid when less was taken.
            $order->update(['total_minor' => $order->total_minor - $spend->minorUnits]);

            return $spend;
        });
    }

    /**
     * Whether this subscription has never successfully collected anything.
     *
     * The second half of the test, and it needs the first: a status alone would put a subscriber who paid
     * for a year and then went back into a trial — which this package does not produce, but a consumer
     * writing rows itself might — on the wrong side. Read off the orders, because a status says what
     * somebody currently is and the question here is what they have ever been.
     *
     * Both halves narrow it to one situation: a trial reaching its end with no first payment behind it. A
     * never-collected active subscription is a different person entirely — they subscribed, their method
     * broke on the first cycle, and that is arrears.
     */
    private function neverCollected(Subscription $subscription): bool
    {
        return ! Order::model()::query()
            ->where('subscription_id', $subscription->getKey())
            ->where('status', OrderStatus::Paid)
            ->exists();
    }

    /** The cycle was paid: book it, move the cycle on, and say so. */
    private function recordSuccess(Subscription $subscription, Order $order, Money $amount, ?string $reference): void
    {
        BillingConnection::connection()->transaction(function () use ($subscription, $order, $reference): void {
            $order->update([
                'status' => OrderStatus::Paid,
                'processed_at' => Carbon::now(),
                'payment_reference' => $reference,
            ]);

            // `cancelNow()` ended the subscription while this payment was on its way. The money is booked, and the row
            // stays as it is: ended, or taken over by a new subscription since.
            if (WaivedOrders::waiverOf($order) instanceof Subscription) {
                return;
            }

            // The last cycle closes the subscription instead of opening another period. A cancellation made
            // it the last one: the period is collected now, and there is nothing after it to bill. Without
            // this the cycle moved on as if nothing had been canceled, and before that the cancellation
            // cleared the schedule outright, so the period was never collected and the row never ended.
            if (! $subscription->collectsInAdvance() && $subscription->endsWithThisPeriod()) {
                $subscription->update([
                    'status' => SubscriptionState::Ended->value,
                    'scheduled_processing_at' => null,
                    ...self::ARREARS_CLEARED,
                ]);

                return;
            }

            // Collected in advance, the payment was for the period the subscription is in, which runs on: the next
            // run is due when it ends, and opens the next period or ends the subscription then, or at the earlier
            // moment the subscription was canceled to. Collected in arrears, the payment closed the period, and the
            // next one opens now.
            //
            // The interval is built from the config this engine already holds, rather than taken as a constructor
            // parameter: the engine is constructed by hand in a dozen places, and a new required argument would be
            // a change to every one of them for a reader that needs nothing else. A shared class rather than a line
            // here, because the effect that writes a subscription's first period asks the same question. Two
            // readings of one fact do not fail loudly when they drift — the first cycle and every cycle after it
            // describe different subscriptions, which reads on an invoice as a period somebody mistyped.
            if ($subscription->collectsInAdvance()) {
                $subscription->update(['scheduled_processing_at' => $subscription->endInsideItsPeriod() ?? $subscription->current_period_end]);
            } else {
                $this->advanceIntoTheNextPeriod($subscription, $this->tierTakenWithThisPeriod($subscription));
            }

            // A collected cycle ends the arrears, whatever the status said. The clock goes with the level: the
            // dunning run escalates by `delinquent_since` alone, so a clock left behind went on warning, charging
            // a fee to and locking out a customer who had paid, and the next failure took it over and found no
            // retry left on a ladder that had run out long before.
            $subscription->update([
                ...($subscription->status === SubscriptionState::PastDue->value ? ['status' => SubscriptionState::Active->value] : []),
                ...self::ARREARS_CLEARED,
            ]);

            // A collected trial is a paying customer, and the status has to say so. Left at `trialing` the
            // presenter goes on reporting a trial that ended — so the account hub says "free trial" to
            // somebody whose card is being charged every month, and any consumer gating on the state grants
            // trial terms to a full subscriber.
            //
            // Read off the date rather than `onTrial()`, which cannot answer this: that helper returns true
            // for any row whose status is `trialing` — deliberately, because a webhook-synced row carries
            // the canonical status and no dates. Asking it here would always say "still trialing" and the
            // transition would never happen.
            //
            // A row with no trial end is one of these too: a trial that was never dated has certainly not
            // got one running. Reaching this line at all means money was just collected from it.
            if ($subscription->status === SubscriptionState::Trialing->value
                && $subscription->trial_ends_at?->isFuture() !== true) {
                $subscription->update(['status' => SubscriptionState::Active->value]);
            }
        });

        // Once the cycle is committed, and not before. A run of its own, as the sweep makes, holds no
        // transaction here, and this happens at once. A webhook effect that settles a held cycle does hold one,
        // and the transaction above is only a savepoint inside it: the document would take the number lock
        // and keep it until that run ends, while the fees below wait on the provider, and a run that rolled
        // back after a fee was charged would put the fee back to open with the money already taken. So all
        // three wait for the commit, and a run that rolls back leaves no document, no announcement and no
        // charge behind it.
        BillingConnection::connection()->afterCommit(function () use ($subscription, $order, $amount, $reference): void {
            // Outside the transaction above, and deliberately. The money is collected and the cycle has moved
            // on; raising the document is a separate concern, and rolling those two back together would undo a
            // correct cycle because a piece of paper failed. The issuer swallows its own failure for the same
            // reason — a missing invoice is recoverable, a cycle that reports failure after taking the money
            // is not.
            $this->invoices?->issue($order->fresh() ?? $order);

            Event::dispatch(new PaymentSucceeded((string) $subscription->owner_id, $amount, $reference ?? (string) $order->id, $subscription->owner_type));

            if ($order->fallback_attempt === FallbackAttempt::Made) {
                $this->reportTheFallback($subscription, $order, $amount);
            }

            // Before the charges of their own are collected, so the interest this cycle owes is among them.
            $this->openDefaultInterest($subscription, $order, $amount);

            // After the cycle, never inside it: the cycle is collected and recorded whatever becomes of a fee.
            $this->collectChargesOfTheirOwn($subscription);
        });
    }

    /**
     * Open the default interest a cycle owes that was paid after the days it may run without, counted from when it
     * fell due, which is when it was first charged. A failure here costs the interest, never the cycle: the money is
     * collected and recorded, so it is logged and the cycle stands.
     */
    private function openDefaultInterest(Subscription $subscription, Order $order, Money $amount): void
    {
        $owner = $this->ownerOf($subscription);

        // A cycle cancelNow() ended is booked when it is paid after all, and owes no interest. Asked of the order, so it
        // is read now: the subscription in hand may be older than the cancellation.
        if (! $this->interest instanceof DefaultInterest || ! $owner instanceof Model || ! $order->created_at instanceof CarbonInterface
            || WaivedOrders::waiverOf($order) instanceof Subscription) {
            return;
        }

        try {
            $this->interest->open($owner, $order, $amount, $order->created_at, Carbon::now(), $this->provider);
        } catch (Throwable $failure) {
            Log::error('billing: the default interest of a cycle paid late could not be opened', [
                'order' => $order->getKey(),
                'exception' => $failure,
            ]);
        }
    }

    /**
     * Collect the owner's open charges of their own, each as a payment of its own, now that a cycle of theirs has been
     * paid: the late fees, the rest of a period whose charge for a change inside it bounced, and a charge on the
     * mandate that was refused or found no mandate.
     *
     * Not before, and that is the whole timing. A fee is opened while the owner is in arrears, which is when their
     * mandate has just been refused; charging it then adds a second refusal to the first. Once a cycle is paid the
     * mandate has just worked, and the fee follows it.
     *
     * A refused charge goes back to open and waits for the next paid cycle. It never starts dunning of its own: a
     * ladder climbed for a fee would add a fee for the fee, on a subscription that is paid up. Where no subscription of
     * the owner runs, it is tried again on the rungs of the ladder, without the mails, fees or interest of the dunning
     * ({@see self::leaveOpen()}).
     *
     * A charge that carries a ladder starts it over with this attempt, so one that ran out does not keep a debit
     * announced now from being drawn on its day.
     *
     * Each charge is claimed by moving it from open to processing in one statement, so two ticks paying two cycles of
     * the same owner cannot both charge it. A charge call that throws leaves its claim where it is, as it does for
     * a cycle: whether money moved is then not known, and releasing it is an operator's decision.
     */
    private function collectChargesOfTheirOwn(Subscription $subscription): void
    {
        $charges = $this->ofTheirOwn(Order::model()::query()
            ->where('owner_type', $subscription->owner_type)
            ->where('owner_id', $subscription->owner_id)
            ->where('provider', $this->provider)
            ->where('status', OrderStatus::Open))
            ->orderBy('id')
            ->get();

        if ($charges->isEmpty()) {
            return;
        }

        $mandate = PaymentMandate::defaultFor($subscription->owner_type, $subscription->owner_id, $this->provider);

        if (! $mandate instanceof PaymentMandate || ! $this->chargeableOffSession($mandate)) {
            return;
        }

        foreach ($charges as $charge) {
            if ($charge->retry_since instanceof CarbonInterface) {
                $charge->update($this->ladderFromNow());
            }

            $this->collectChargeOfItsOwn($charge, $mandate);
        }
    }

    /**
     * Claim one open charge of its own and charge it, leaving it paid, in flight, or open: the reason it is open where the
     * provider refused it or the notice of its direct debit has nobody to go to, and null otherwise.
     */
    private function collectChargeOfItsOwn(Order $charge, PaymentMandate $mandate): ?string
    {
        $announced = $this->chargeAnnounced($charge, $mandate);

        if ($announced === null) {
            // Nobody to tell, so nothing announced the debit. It is not drawn unannounced, and the attempt counts as failed.
            Log::warning('billing: a direct debit waits, its notice has nobody to go to', [
                'order' => $charge->getKey(),
            ]);
            $this->leaveUncollected($charge, 'nobody_to_notify');

            return 'nobody_to_notify';
        }

        if (! $announced) {
            return null;
        }

        // The claim uses up the notice in the same transaction, so a claimed charge never leaves it behind for a second
        // debit, also where the call below throws and nobody learns whether money moved.
        $claimed = BillingConnection::connection()->transaction(function () use ($charge): bool {
            $taken = Order::model()::query()
                ->whereKey($charge->getKey())
                ->where('status', OrderStatus::Open)
                ->update(['status' => OrderStatus::Processing]) === 1;

            if ($taken) {
                $this->notices?->markDrawn($charge);
            }

            return $taken;
        });

        if (! $claimed) {
            return null;
        }

        $charge->refresh();

        try {
            // Built before the question below, because reading the lines and the person's language can run the application's code.
            $narrative = new ChargeNarrative($this->descriptionOfItsOwn($charge));

            // `cancelNow()` closes open charges only, so one claimed just before it is closed here instead of drawn.
            $result = WaivedOrders::waiverOf($charge) instanceof Subscription ? null : $this->rails->offSessionCharge(
                $charge->total(),
                $mandate->toReference(),
                (string) $charge->id,
                null,
                $narrative,
            );
        } catch (Throwable $failure) {
            Log::error('billing: a late fee or a proration could not be charged', [
                'order' => $charge->getKey(),
                'provider' => $this->provider,
                'exception' => $failure,
            ]);

            return null;
        }

        if (! $result instanceof ChargeResult) {
            $this->leaveOpen($charge, 'waived');

            return null;
        }

        if ($result->successful) {
            $this->closeChargeOfItsOwn($charge, $result->reference);

            return null;
        }

        // In flight, like a bank debit on a cycle: settled or refused later by the webhook.
        if (! $result->failed()) {
            $charge->update(['payment_reference' => $result->reference]);

            return null;
        }

        $reason = $result->failureReason ?? 'charge_refused';

        // A charge cancelNow() waived meanwhile keeps the reference, so that the provider's report of this refusal finds
        // it. Any other one gives the reference up again where it is left open.
        $charge->update(['payment_reference' => $result->reference]);
        $this->leaveOpen($charge, $reason);

        return $reason;
    }

    /**
     * What the charge says it is for: its own line, which names the rung that raised a fee or the change a proration
     * charges for, and the first line of a charge on the mandate.
     */
    private function descriptionOfItsOwn(Order $charge): string
    {
        $line = $charge->items()->whereIn('type', self::CHARGES_OF_THEIR_OWN)->first()
            ?? $charge->items()->where('type', '!=', OrderItemType::Credit)->orderBy('id')->first();
        $description = $line instanceof OrderItem ? trim($line->description) : '';

        if ($description !== '') {
            return $description;
        }

        return $this->descriptions?->forLateFee('', LineDescriptions::languageFor($this->ownerFor($charge->owner_type, $charge->owner_id))) ?? 'Late fee';
    }

    /**
     * Book a charge of its own as paid and raise its document: outside the scope of VAT for a late fee, taxed as the
     * period for the rest of a period. A chargeback collected again raises none, because it pays the invoice of its
     * period, and it ends the arrears it opened. A charge on the mandate that turns paid here is announced, once.
     */
    private function closeChargeOfItsOwn(Order $charge, ?string $reference): void
    {
        $paidBefore = $charge->status === OrderStatus::Paid;

        $charge->update([
            'status' => OrderStatus::Paid,
            'processed_at' => Carbon::now(),
            'payment_reference' => $reference,
        ]);

        if ($charge->isChargeback()) {
            $this->endTheArrearsOf($charge);

            return;
        }

        $this->invoices?->issue($charge->fresh() ?? $charge);

        if (! $paidBefore && $charge->isChargeOnTheMandate()) {
            Event::dispatch(new ChargeOnTheMandatePaid($charge, $this->referenceOfTheCharge($charge)));
        }
    }

    /** The reference a charge on the mandate was charged under, without the owner its order's reference adds to it. */
    private function referenceOfTheCharge(Order $charge): string
    {
        return substr((string) $charge->reference, strlen(Order::CHARGE_ON_THE_MANDATE.$charge->owner_type.':'.$charge->owner_id.':'));
    }

    /**
     * The cycle whose charge is in flight under this reference, or null for anything else.
     *
     * A cycle names its subscription. Once that row is deleted, the foreign key nulls the column on every
     * engine that enforces it, so a cycle is known by the period it bills as well: a one-time purchase and
     * a late fee carry neither. The rest of a period charged for a change inside it carries both, and is told
     * apart by its line: settled as a cycle, it would open the next period. A charge on the mandate may name the
     * period it supplied, and is told apart by its reference.
     */
    private function cycleInFlight(string $paymentReference): ?Order
    {
        $cycle = Order::model()::query()
            ->where('provider', $this->provider)
            ->where('payment_reference', $paymentReference)
            ->where('status', OrderStatus::Processing)
            ->where(static fn (Builder $named): Builder => $named
                ->whereNotNull('subscription_id')
                ->orWhereNotNull('period_start'))
            ->whereDoesntHave('items', static fn (Builder $query): Builder => $query->where('type', OrderItemType::Proration))
            ->where(static fn (Builder $kind): Builder => $kind
                ->whereNull('reference')
                ->orWhere('reference', 'not like', Order::CHARGE_ON_THE_MANDATE.'%'))
            ->first();

        return $cycle instanceof Order ? $cycle : null;
    }

    /**
     * The collected cycle whose payment carries this reference, or null for anything else.
     *
     * Told apart from the other orders the way {@see self::cycleInFlight()} tells a cycle in flight, only paid.
     */
    private function paidCycle(string $paymentReference): ?Order
    {
        $cycle = Order::model()::query()
            ->where('provider', $this->provider)
            ->where('payment_reference', $paymentReference)
            ->where('status', OrderStatus::Paid)
            ->where(static fn (Builder $named): Builder => $named
                ->whereNotNull('subscription_id')
                ->orWhereNotNull('period_start'))
            ->whereDoesntHave('items', static fn (Builder $query): Builder => $query->whereIn('type', self::CHARGES_OF_THEIR_OWN))
            ->where(static fn (Builder $kind): Builder => $kind
                ->whereNull('reference')
                ->orWhere('reference', 'not like', Order::CHARGE_ON_THE_MANDATE.'%'))
            ->first();

        return $cycle instanceof Order ? $cycle : null;
    }

    /** The charge of its own whose payment is in flight under this reference, or null for anything else. */
    private function chargeOfItsOwnInFlight(string $paymentReference): ?Order
    {
        $charge = $this->ofTheirOwn(Order::model()::query()
            ->where('provider', $this->provider)
            ->where('payment_reference', $paymentReference)
            ->where('status', OrderStatus::Processing))
            ->first();

        return $charge instanceof Order ? $charge : null;
    }

    /**
     * The orders among these that this engine charges on their own rather than as a cycle.
     *
     * A late fee and the rest of a period are known by their line, whose type the engine writes. A charge on the
     * mandate is known by its reference, because its lines carry the types the application chose
     * ({@see self::chargeOnTheMandate()}).
     *
     * @param  Builder<Order>  $orders
     * @return Builder<Order>
     */
    private function ofTheirOwn(Builder $orders): Builder
    {
        return $orders->where(static fn (Builder $own): Builder => $own
            ->whereHas('items', static fn (Builder $query): Builder => $query->whereIn('type', self::CHARGES_OF_THEIR_OWN))
            ->orWhere('reference', 'like', Order::CHARGE_ON_THE_MANDATE.'%'));
    }

    /**
     * Hand a cycle the default could not pay to the owner's fallback, once and before any dunning: true when it did.
     *
     * Nothing is dunned and the status does not move, because nothing is owed yet that the fallback may still pay. The
     * order waits as a failed one with its fallback due, which is how the next run finds it, and that run is due at
     * once. Announcing a direct debit and charging are its work, so a fallback drawn by direct debit is announced
     * before it is drawn, like any other.
     *
     * Not when the cycle had its turn already, when the owner keeps no fallback that can be charged off-session, or when
     * the fallback is the mandate that just failed, which is what is left when it stood in for a revoked default.
     *
     * True as well where `cancelNow()` waived the cycle meanwhile: it is closed then, nothing is handed on, and no
     * caller books a failure for it.
     */
    private function handToTheFallback(Subscription $subscription, Order $order, ?PaymentMandate $refused): bool
    {
        if ($order->fallback_attempt instanceof FallbackAttempt) {
            return false;
        }

        $fallback = PaymentMandate::fallbackFor($subscription->owner_type, $subscription->owner_id, $this->provider);

        if (! $fallback instanceof PaymentMandate || ! $this->chargeableOffSession($fallback)
            || ($refused instanceof PaymentMandate && $fallback->is($refused))) {
            return false;
        }

        $handedOn = $this->writeFailedCycle($subscription, $order, [
            'status' => OrderStatus::Failed,
            'processed_at' => Carbon::now(),
            'fallback_attempt' => FallbackAttempt::Due,
            'fallback_mandate_reference' => $fallback->mandate_reference,
        ], ['scheduled_processing_at' => Carbon::now()]);

        if ($handedOn) {
            Log::info('billing: the default could not pay a cycle, so its fallback is charged next', [
                'subscription' => $subscription->getKey(),
                'order' => $order->id,
            ]);
        }

        return true;
    }

    /**
     * The mandate a cycle was handed to as its fallback, while it is still the owner's and chargeable. Named by the
     * order, so a fallback the owner changes in between does not change which mandate this cycle charges.
     */
    private function fallbackHandedTo(Subscription $subscription, Order $order): ?PaymentMandate
    {
        $mandate = $this->mandateNamedBy($subscription, $order);

        return $mandate instanceof PaymentMandate && $mandate->status === PaymentMandate::CHARGEABLE ? $mandate : null;
    }

    /** The mandate the order names as its fallback, whatever its status now. */
    private function mandateNamedBy(Subscription $subscription, Order $order): ?PaymentMandate
    {
        if ($order->fallback_mandate_reference === null) {
            return null;
        }

        $mandate = PaymentMandate::model()::query()
            ->where('owner_type', $subscription->owner_type)
            ->where('owner_id', $subscription->owner_id)
            ->where('provider', $this->provider)
            ->where('mandate_reference', $order->fallback_mandate_reference)
            ->first();

        return $mandate instanceof PaymentMandate ? $mandate : null;
    }

    /**
     * Tell the owner that the fallback paid a cycle, with the method that was charged. After the cycle is committed, as
     * the receipt's event is, so a run that rolls back tells nobody.
     */
    private function reportTheFallback(Subscription $subscription, Order $order, Money $amount): void
    {
        $owner = $this->ownerOf($subscription);
        $mandate = $this->mandateNamedBy($subscription, $order);

        if (! $owner instanceof Model || ! $mandate instanceof PaymentMandate) {
            return;
        }

        Event::dispatch(new FallbackPaymentMethodCharged($owner, $amount, $mandate->toPaymentMethod(), (string) $order->id));
    }

    /**
     * The cycle was not paid: book it and hand the subscriber to dunning.
     *
     * The cycle is deliberately not advanced. Moving it would re-date the service the customer is paying
     * for and lose the unpaid period entirely; the retry belongs inside the period it failed in, which is
     * what `scheduled_processing_at` being its own column makes possible.
     */
    private function recordFailure(Subscription $subscription, Order $order, Money $amount, string $reason): void
    {
        $since = $subscription->delinquent_since ?? Carbon::now();

        $inArrears = $this->writeFailedCycle($subscription, $order, ['status' => OrderStatus::Failed, 'processed_at' => Carbon::now()], [
            'status' => SubscriptionState::PastDue->value,
            'delinquent_since' => $since,
            // Without this the cycle was never retried at all: the row kept the due date it had
            // already been processed on, the claim refused to reopen a failed order, and the
            // subscriber sat in past_due while nobody ever collected again.
            'scheduled_processing_at' => $this->nextAttemptAfter($since),
        ]);

        if (! $inArrears) {
            return;
        }

        Log::info('billing: a due cycle was not collected', [
            'subscription' => $subscription->getKey(),
            'order' => $order->id,
            'reason' => $reason,
        ]);

        Event::dispatch(new PaymentFailed((string) $subscription->owner_id, $amount, (string) $order->id, ownerType: $subscription->owner_type));
    }

    /**
     * Write a cycle's failed order and then what follows for its subscription, or say false where `cancelNow()` waived
     * the cycle meanwhile ({@see WaivedOrders}): the subscription is left as it is then, and the order is closed as a
     * refused cycle of it is.
     *
     * The subscription's row is locked before the order is written, the sequence in which `cancelNow()` takes the two.
     *
     * @param  array<string, mixed>  $failed  what is written to the order
     * @param  array<string, mixed>  $follows  what is written to the subscription
     */
    private function writeFailedCycle(Subscription $subscription, Order $order, array $failed, array $follows): bool
    {
        return BillingConnection::connection()->transaction(function () use ($subscription, $order, $failed, $follows): bool {
            $row = Subscription::model()::query()->whereKey($subscription->getKey())->lockForUpdate();
            $row->first();

            $order->update($failed);

            // Read again, and locked: a listener on the order may have ended the subscription just now, and inside an
            // outer transaction MySQL answers a plain read with the row as that transaction first saw it.
            $current = $row->first();

            if ($current instanceof Subscription && WaivedOrders::covers($current, $order)) {
                $this->closeRefusedCycle($order, $current);

                return false;
            }

            $subscription->update($follows);

            return true;
        });
    }

    /**
     * When the next collection attempt is due, or null once the ladder is exhausted.
     *
     * The clock runs from when the arrears started, not from the last attempt — a ladder anchored to
     * attempts drifts further out with every retry, so a subscriber who fails on day one and again on day
     * four would reach the final notice a week later than the configuration says.
     *
     * Null when no rung is left. The subscription then stays past_due for the expiry sweep to act on
     * rather than being retried forever: a card that has refused three times over two weeks is not going
     * to succeed on the fourth, and each attempt costs a fee and counts against the merchant. A default mandate
     * that changes after the last attempt plans one attempt more ({@see self::rearmExhaustedLadders()}).
     */
    private function nextAttemptAfter(CarbonInterface $since): ?Carbon
    {
        if (! $this->ladder instanceof ConfigDunningLadder) {
            return null;
        }

        $elapsed = Carbon::instance($since)->diffInDays(Carbon::now());

        foreach ($this->ladder->levels() as $level) {
            if ($level->afterDays > $elapsed) {
                return Carbon::instance($since)->addDays($level->afterDays);
            }
        }

        return null;
    }

    /**
     * Whether this mandate's method can carry a merchant-initiated charge.
     *
     * True when no capabilities were supplied, because that is the behavior every caller had before this
     * check existed and silently refusing every cycle would be a far worse default than not checking.
     *
     * A mandate with no method recorded is allowed through: the provider issued it, and refusing on
     * missing metadata would strand a subscriber over a blank column rather than a real constraint.
     */
    private function chargeableOffSession(PaymentMandate $mandate): bool
    {
        if (! $this->capabilities instanceof DriverCapabilities) {
            return true;
        }

        $method = trim($mandate->method);

        return $method === '' || $this->capabilities->canRecurWith($method);
    }

    /**
     * Resolve the subscription's owner back to a model through the morph map.
     *
     * The same shape ScheduledSwapRunner and AdvanceDunningCommand use, and for the same reason: the owner
     * is the consumer's model, so there is no relation on the subscription to follow — only a morph type
     * the application registered. An owner that cannot be resolved (deleted between the sweep selecting the
     * row and this running) yields null rather than an exception, because a missing owner is an ordinary
     * race here, not a defect.
     */
    private function ownerOf(Subscription $subscription): ?Model
    {
        return $this->ownerFor($subscription->owner_type, $subscription->owner_id);
    }

    /**
     * The same lookup keyed by the morph pair itself, for a caller holding an order rather than a
     * subscription — the two rows carry the same pair, and a cycle can outlive the subscription that
     * started it.
     */
    private function ownerFor(?string $ownerType, int|string|null $ownerId): ?Model
    {
        $class = Relation::getMorphedModel((string) $ownerType) ?? $ownerType;

        if (! is_string($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        $owner = $class::query()->find($ownerId);

        return $owner instanceof Model ? $owner : null;
    }

    /**
     * What the customer should read on this charge.
     *
     * This layer is the only one that can answer it. The rails see an amount and a mandate; the order knows
     * the span; the subscription knows the tier. Assembling the sentence anywhere lower would mean handing
     * the driver a subscription, which is the coupling the two-layer split exists to prevent.
     *
     * The order's period, not the subscription's current one. They hold the same value while the cycle is
     * being collected and stop agreeing the moment it advances — a charge held pending over a period
     * rollover would then be described as paying for the period after the one it actually paid for.
     */
    private function narrate(Subscription $subscription, Order $order): ChargeNarrative
    {
        return new ChargeNarrative(
            $this->serviceName($subscription),
            $order->period_start,
            $order->period_end,
        );
    }

    /**
     * The name of the plan as the line on the invoice states it, in the language of the owner.
     *
     * `ChargeNarrative` refuses a blank service, since a bare period in brackets reads as intentional, and a blank
     * here would fail a charge that has nothing else wrong with it. So a tier that has no name at all is charged
     * under the word for a subscription.
     *
     * An engine built without {@see LineDescriptions} takes the tier's configured label, its key where the label is
     * blank (`label` is optional in the shipped config and an operator can set it to ""), and `Subscription` where
     * both are. The key is a poorer name than a label and a much better one than the generic word, because it still
     * tells the subscriber which of their plans this was and tells support which tier to open.
     */
    private function serviceName(Subscription $subscription): string
    {
        $tier = $subscription->tier_key;

        if ($this->descriptions instanceof LineDescriptions) {
            $locale = LineDescriptions::languageFor($this->ownerOf($subscription));
            $name = $this->descriptions->forPlan($tier, $locale);

            return trim($name) === '' ? $this->descriptions->forPlan(null, $locale) : $name;
        }

        $label = $tier === null ? null : KeyedConfig::setting($this->config, 'billing.tiers', $tier, 'label');

        foreach ([$label, $tier] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        return 'Subscription';
    }

    /**
     * What a period of this subscription costs, or null when nothing prices it: its tier's price, and for a consumer's
     * year that went on month by month the month it goes on at. A tier sold at another interval than the one the period
     * was cut to costs its rate for the period's time ({@see PeriodPlan::scaled()}).
     */
    private function planFor(Subscription $subscription): ?Money
    {
        $tier = $subscription->tier_key;

        if ($tier === null) {
            return null;
        }

        $interval = new TierInterval($this->config)->for($tier);

        if ($subscription->billing_interval === BillingInterval::Month && $interval === BillingInterval::Year) {
            // A tier the customer changed to while the year went on month by month may name no monthly price, and goes on
            // at a twelfth of its year rather than leaving the period unpriced.
            $month = $this->monthAfterTheYear($subscription) ?? $this->twelfthOf($tier);

            return $month instanceof Money ? PeriodPlan::scaled($month, BillingInterval::Month, $subscription) : null;
        }

        $own = $this->ownPrice($tier);

        return $own instanceof Money ? PeriodPlan::scaled($this->changedPrice($subscription, $tier, $own), $interval, $subscription) : null;
    }

    /**
     * Open the period after this one: a month where a consumer's year ends, the tier's own interval otherwise. The row
     * keeps the month it goes on at, which prices every period after.
     *
     * @param  string|null  $newTier  the tier a plan change moves to as this period ends, which opens a contract of its own
     */
    private function advanceIntoTheNextPeriod(Subscription $subscription, ?string $newTier): void
    {
        [$interval, $kept] = $this->nextInterval($subscription, $newTier);

        if ($subscription->billing_interval !== $kept) {
            $subscription->forceFill(['billing_interval' => $kept]);
        }

        $subscription->advanceCycle($interval);
    }

    /**
     * The interval of the period after this one, and the `billing_interval` the row keeps for it.
     *
     * A consumer may not be held to a further year by staying silent, so a consumer's year goes on month by month once
     * it ends, and stays a month after. It stays a year where the customer is a business, where a further year was
     * booked for the year ending now, where the driver arranges no annual terms, and where a plan change opens a new
     * contract at this moment, which runs at the new tier's own interval. A tier sold monthly keeps its month.
     *
     * Collected in advance, the engine has taken the new tier by the time it asks. Collected in arrears, the run closes
     * the period before the scheduled change is applied, so the new tier is named here and its interval read.
     *
     * @param  string|null  $newTier  the tier a plan change moves to as this period ends
     * @param  bool  $quietly  whether a year that renews for want of a monthly price goes unlogged, for a preview
     * @return array{BillingInterval, BillingInterval|null}
     */
    private function nextInterval(Subscription $subscription, ?string $newTier, bool $quietly = false): array
    {
        $own = new TierInterval($this->config)->for($newTier ?? $subscription->tier_key);

        if ($newTier !== null || $own !== BillingInterval::Year) {
            return [$own, null];
        }

        if ($subscription->billing_interval === BillingInterval::Month || $this->aConsumersYearEnds($subscription, $quietly)) {
            return [BillingInterval::Month, BillingInterval::Month];
        }

        return [$own, null];
    }

    /** The tier a plan change scheduled for the end of this period moves to, which opens the next period, or null. */
    private function tierTakenWithThisPeriod(Subscription $subscription): ?string
    {
        $at = $subscription->scheduled_swap_at;
        $end = $subscription->current_period_end;

        return $at instanceof Carbon && $end instanceof Carbon && $at->lessThanOrEqualTo($end) ? $subscription->scheduled_tier_key : null;
    }

    /**
     * Whether the year that ends now is a consumer's that goes on month by month: the period that ends ran for a year,
     * the driver arranges annual terms for the subscription, the customer is a consumer, and no further year was booked
     * for it. A shorter period opens the year rather than ending it: the trial before it, or the rest of a month on a
     * tier the customer changed for a yearly one. A subscription billed from lines of its own, and a tier with no
     * monthly price to go on at, renew as a year, and the log says so unless the question comes from a preview.
     */
    private function aConsumersYearEnds(Subscription $subscription, bool $quietly): bool
    {
        $container = Container::getInstance();
        $owner = $this->ownerOf($subscription);
        $start = $subscription->current_period_start;
        $end = $subscription->current_period_end;

        if (! $owner instanceof Model || ! $start instanceof Carbon || ! $end instanceof Carbon
            || BillingInterval::Year->advance($start)->greaterThan($end)) {
            return false;
        }

        $terms = $container->make(AnnualTerms::class);

        if (! $terms->arranges($subscription)
            || ($subscription->customer_type ?? $container->make(CustomerTypes::class)->of($owner)) !== CustomerType::Consumer
            || $terms->furtherYearBooked($owner, $subscription, CarbonImmutable::instance($end))) {
            return false;
        }

        // Lines carry amounts of their own, a fixed one the amount of a year, and the engine knows the month of the tier
        // and of nothing else on the subscription, as a provider's schedule does.
        $reason = match (true) {
            $this->pricer instanceof CycleItemPricer && $subscription->items()->exists() => 'it is billed from lines of its own, and the engine knows the monthly price of its tier only',
            ! $this->monthAfterTheYear($subscription) instanceof Money => 'its tier has no monthly price to go on at',
            default => null,
        };

        if ($reason === null) {
            return true;
        }

        if (! $quietly) {
            Log::error("billing: a consumer's year renews as a year, since {$reason}", [
                'tier' => $subscription->tier_key,
                'subscription' => $subscription->getKey(),
            ]);
        }

        return false;
    }

    /**
     * What a consumer's year goes on at each month: the tier's monthly price, or a twelfth of the price of its year,
     * rounded down, for a subscription that began before its terms named a monthly price.
     */
    private function monthAfterTheYear(Subscription $subscription): ?Money
    {
        $tier = (string) $subscription->tier_key;

        if ($subscription->monthly_terms_at !== null) {
            return Container::getInstance()->make(AnnualTerms::class)->plansFor($subscription)->planFor($tier, BillingInterval::Month)?->amount;
        }

        return $this->twelfthOf($tier);
    }

    /** The tier's price for the cycle the subscription is in, after a declared price change that holds for it by then. */
    private function changedPrice(Subscription $subscription, string $tier, Money $own): Money
    {
        return $this->priceChanges instanceof PriceChanges ? $this->priceChanges->priceFor($subscription, $tier, $own) : $own;
    }

    /** A twelfth of the price of the tier's year, rounded down, or null when nothing prices it. */
    private function twelfthOf(string $tier): ?Money
    {
        $year = $this->ownPrice($tier);

        return $year instanceof Money ? Money::of(intdiv($year->minorUnits, 12), $year->currency) : null;
    }

    /** What the tier costs at its own interval, or null when nothing prices it. */
    private function ownPrice(string $tier): ?Money
    {
        $price = KeyedConfig::setting($this->config, 'billing.tiers', $tier, 'price_display');

        if (! is_array($price) || ! is_int($price['amount'] ?? null) || ! is_string($price['currency'] ?? null)) {
            return null;
        }

        return Money::of($price['amount'], $price['currency']);
    }
}
