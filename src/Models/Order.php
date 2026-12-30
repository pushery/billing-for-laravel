<?php

declare(strict_types=1);

namespace Pushery\Billing\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Pushery\Billing\Casts\UtcDateTime;
use Pushery\Billing\Contracts\ChargesOnTheMandate;
use Pushery\Billing\Enums\FallbackAttempt;
use Pushery\Billing\Enums\OrderItemType;
use Pushery\Billing\Enums\OrderStatus;
use Pushery\Billing\Models\Concerns\Replaceable;
use Pushery\Billing\Models\Concerns\StoresMomentsWithTheirOffset;
use Pushery\Billing\Support\WaivedOrders;
use Pushery\Billing\ValueObjects\Money;

/**
 * A local order: the billing unit a driver without a provider-side order model assembles for a due cycle,
 * processes, and produces an invoice from.
 *
 * The total is authoritative on the row (summed from the items when the order is assembled), so reading it
 * never touches the item rows or a provider. Dates are UTC instants, like every other provider timestamp in
 * the schema.
 *
 * @property int $id
 * @property string $owner_type
 * @property int $owner_id
 * @property string $provider
 * @property ?int $subscription_id
 * @property int $total_minor
 * @property string $currency
 * @property OrderStatus $status
 * @property ?Carbon $period_start
 * @property ?Carbon $period_end
 * @property ?Carbon $processed_at
 * @property ?string $payment_reference
 * @property ?FallbackAttempt $fallback_attempt where the cycle stands with the owner's fallback mandate, null when it never needed it
 * @property ?string $fallback_mandate_reference the fallback mandate the cycle was handed to
 * @property ?string $reference the order's own key, unique where set: a late fee's dunning reference, or a charge on the mandate's
 * @property ?string $chargeback_reference the chargeback that failed this cycle and still stands: the provider's id of the chargeback, or of the payment where the provider named none
 * @property ?Carbon $retry_since since when the dunning ladder of this charge of its own runs, null where none does
 * @property ?Carbon $retry_at when a run tries the charge again; null beside retry_since once the last rung has passed
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at when this row last moved — how a charge that has been in flight too long is spotted
 */
class Order extends Model
{
    use Replaceable;
    use StoresMomentsWithTheirOffset;

    /**
     * The prefix of the reference a charge on the mandate carries, followed by its owner and the application's own
     * reference ({@see ChargesOnTheMandate}).
     */
    public const string CHARGE_ON_THE_MANDATE = 'charge:';

    /**
     * The prefix of the reference a chargeback collected again carries, followed by its subscription and the
     * provider's id of the chargeback.
     */
    public const string CHARGEBACK = 'chargeback:';

    /**
     * How long a claim may sit unanswered before it counts as abandoned.
     *
     * Six hours, and the number is not chosen here — it is the boundary `billing:doctor` has always
     * reported a stranded claim at. Defining it once is the point: a resume that fired before the
     * diagnostic reported it would act on cycles an operator was never told about, and one that fired
     * later would leave a report standing with nothing able to act on it. Two numbers that must agree
     * and are written down twice are two numbers that will disagree.
     */
    public const int ABANDONED_CLAIM_HOURS = 6;

    protected $table = 'billing_orders';

    /** @var list<string> */
    protected $fillable = [
        'owner_type', 'owner_id', 'provider', 'subscription_id', 'total_minor', 'currency',
        'status', 'period_start', 'period_end', 'processed_at', 'payment_reference', 'reference',
        'fallback_attempt', 'fallback_mandate_reference', 'chargeback_reference', 'retry_since', 'retry_at',
    ];

    /**
     * The same defaults the schema carries, so a row that was just created reads like one that was read back.
     *
     * Without them a model created without these columns holds null for each, while the row the database
     * stores holds the value — a disagreement that lasts only until somebody re-reads, which is exactly why
     * it hides.
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'status' => 'open',
    ];

    /** @var array<string,string> */
    protected $casts = [
        'subscription_id' => 'integer',
        'total_minor' => 'integer',
        'status' => OrderStatus::class,
        'fallback_attempt' => FallbackAttempt::class,
        'period_start' => UtcDateTime::class,
        'period_end' => UtcDateTime::class,
        'processed_at' => UtcDateTime::class,
        'retry_since' => UtcDateTime::class,
        'retry_at' => UtcDateTime::class,
    ];

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::model(), 'order_id');
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::model(), 'subscription_id');
    }

    /** The order total as Money. */
    public function total(): Money
    {
        return Money::of($this->total_minor, $this->currency);
    }

    /**
     * Whether this order is a late fee: no subscription behind it, and a late-fee line in it.
     *
     * One answer for the engine that collects the fee and the issuer that documents it, because the two decide
     * opposite things from it: the engine that no period is advanced, the issuer that no tax is stated.
     */
    public function isLateFee(): bool
    {
        return $this->subscription_id === null
            && $this->items()->where('type', OrderItemType::LateFee)->exists();
    }

    /**
     * Whether this order is default interest on a cycle paid late: no subscription behind it, and an interest line in it.
     *
     * The engine and the issuer read it as they read {@see self::isLateFee()}: no period is advanced, and no tax is
     * stated.
     */
    public function isLateInterest(): bool
    {
        return $this->subscription_id === null
            && $this->items()->where('type', OrderItemType::LateInterest)->exists();
    }

    /** Whether this order collects again what a payer took back from a period that is over: a chargeback line in it. */
    public function isChargeback(): bool
    {
        return $this->items()->where('type', OrderItemType::Chargeback)->exists();
    }

    /**
     * Whether this order charges the rest of a period for a change inside it: a proration line in it.
     *
     * Such an order names the days it covers, as a cycle does, and its subscription for as long as that row exists, so
     * this is what keeps the engine from settling it as one: settling a cycle opens the next period, and this order
     * opens nothing.
     */
    public function isProration(): bool
    {
        return $this->items()->where('type', OrderItemType::Proration)->exists();
    }

    /**
     * Whether this order is a charge on the mandate: no subscription behind it, and the reference such a charge carries.
     *
     * Its lines carry the types the application chose, so the reference is what tells it apart: the engine collects it as
     * a charge of its own, and the issuer taxes it as what its lines say they supply.
     */
    public function isChargeOnTheMandate(): bool
    {
        return $this->subscription_id === null
            && $this->reference !== null
            && str_starts_with($this->reference, self::CHARGE_ON_THE_MANDATE);
    }

    /**
     * Whether nothing is owed for this order any more, because `cancelNow()` ended its subscription after it was
     * written.
     *
     * An application with a listener of its own on `PaymentFailed` asks this before it turns to the customer: a waived
     * order is none of their concern any more. It answers for a charge that names no `subscription_id` as well: a
     * chargeback opened again, a late fee, default interest and the lump sum. The answer is about what is still owed,
     * so it is true for an order paid before the subscription ended, too.
     */
    public function isWaived(): bool
    {
        return WaivedOrders::waiverOf($this) instanceof Subscription;
    }

    /**
     * Whether a subscription of this order's owner at its provider still runs: one in {@see Subscription::COLLECTED_STATES},
     * other than one the next run only ends, which has nothing scheduled and an end that has come.
     *
     * A charge of its own waits for the next cycle such a subscription pays. Where none runs, that cycle never comes, and the
     * engine tries the charge again on the rungs of the dunning ladder.
     *
     * @internal
     */
    public function ownerHasARunningSubscription(): bool
    {
        return Subscription::model()::query()
            ->where('owner_type', $this->owner_type)
            ->where('owner_id', $this->owner_id)
            ->where('provider', $this->provider)
            ->whereIn('status', Subscription::COLLECTED_STATES)
            ->where(static fn (Builder $running): Builder => $running
                ->whereNotNull('scheduled_processing_at')
                ->orWhereNull('ends_at')
                ->orWhere('ends_at', '>', Carbon::now()->utc()))
            ->exists();
    }

    /**
     * Whether this order's claim was abandoned: taken, never charged, and old enough that nothing is coming.
     *
     * Three conditions, and each one is load-bearing:
     *
     *  - `processing` — a paid cycle is finished and a failed one is already back on the dunning path;
     *  - **no payment reference** — the engine writes one the moment the provider answers, in either
     *    direction, so its absence is the closest thing there is to "the provider was never called".
     *    It is not a proof: a process that died mid-call leaves no reference and may still have created
     *    a payment. That residual is why releasing a claim is an operator's decision and not a sweep's;
     *  - **the attempt is older than {@see self::ABANDONED_CLAIM_HOURS}** — a charge takes seconds to a
     *    minute, so a younger claim is almost certainly still in flight, and acting on one is how a cycle
     *    gets billed twice by a process racing itself. The time of the attempt counts, which is when the
     *    row last moved, not the day the order was written: the same order is claimed anew for every retry.
     */
    public function isAbandonedClaim(?CarbonInterface $now = null): bool
    {
        return $this->status === OrderStatus::Processing
            && $this->payment_reference === null
            && $this->updated_at instanceof CarbonInterface
            && $this->updated_at->lessThan($this->abandonedBefore($now));
    }

    /**
     * The same three conditions as a query, for a caller counting rows rather than holding one.
     *
     * Deliberately beside {@see self::isAbandonedClaim()} rather than derived from it — a builder and an
     * in-memory predicate cannot share an expression without a layer that would obscure both. What holds
     * them together is a test that runs them over the same rows and requires the same answer, which is a
     * stronger guarantee than shared code that is merely believed to mean the same thing.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAbandonedClaims(Builder $query, ?CarbonInterface $now = null): void
    {
        $query->where('status', OrderStatus::Processing)
            ->whereNull('payment_reference')
            ->where('updated_at', '<', $this->abandonedBefore($now));
    }

    /** The instant an attempt must predate for its claim to count as abandoned. */
    private function abandonedBefore(?CarbonInterface $now = null): CarbonInterface
    {
        return ($now instanceof CarbonInterface ? $now->copy() : Carbon::now())
            ->subHours(self::ABANDONED_CLAIM_HOURS);
    }
}
