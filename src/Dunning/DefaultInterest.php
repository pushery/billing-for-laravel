<?php

declare(strict_types=1);

namespace Pushery\Billing\Dunning;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Pushery\Billing\Contracts\BaseInterestRates;
use Pushery\Billing\Contracts\IdentifiesBusinessBuyers;
use Pushery\Billing\Enums\OrderItemType;
use Pushery\Billing\Enums\OrderStatus;
use Pushery\Billing\Models\Order;
use Pushery\Billing\Models\OrderItem;
use Pushery\Billing\Support\BillingConnection;
use Pushery\Billing\Support\LocalizedMoney;
use Pushery\Billing\Support\LocalizedNumber;
use Pushery\Billing\ValueObjects\Money;
use RoundingMode;

/**
 * Default interest on a cycle paid late, opened as an order of its own once the cycle is paid.
 *
 * It runs from the day after `billing.dunning_interest.after_days` days have passed since the cycle fell due, which is
 * when it was first charged, until the day its payment is recorded, both counted. Each day earns at the rate that held
 * on that day: the base rate of {@see BaseInterestRates} plus the surcharge for the owner's kind, a business or a
 * consumer, in percentage points. A day is a 365th of its year, or a 366th in a leap year. The amount is the one the
 * cycle collected, and the sum is rounded to a minor unit once, half up.
 *
 * ## Why an order of its own
 *
 * Interest for a delay is compensation, not the price of a supply, so its document is outside the scope of VAT as a
 * late fee's is, and it cannot share a document with a cycle. It is collected the way a late fee is: the engine
 * charges it right after the cycle that made it owed.
 *
 * ## Idempotent on the cycle
 *
 * The order carries `interest:<cycle id>` in its unique reference, so a second attempt to open it for the same cycle
 * loses the insert and is told nothing.
 */
final readonly class DefaultInterest
{
    /** The prefix of an interest order's reference; the id of the cycle it is charged for follows it. */
    public const string REFERENCE = 'interest:';

    /** The prefix of a lump sum order's reference; the id of the cycle it is charged for follows it. */
    public const string LUMP_SUM_REFERENCE = 'interest-lump-sum:';

    public function __construct(
        private Repository $config,
        private BaseInterestRates $rates,
        private IdentifiesBusinessBuyers $buyers,
    ) {}

    /**
     * Open the interest owed for a cycle that fell due on $due and was paid on $paidOn, and for a business the lump sum
     * beside it. Nothing where the interest is off or where the payment came before the first day that earns it. The
     * interest alone is left out where it comes to less than a minor unit.
     */
    public function open(Model $owner, Order $cycle, Money $amount, DateTimeInterface $due, DateTimeInterface $paidOn, string $provider): void
    {
        $afterDays = $this->config->get('billing.dunning_interest.after_days');

        if (! is_numeric($afterDays) || (int) $afterDays < 0 || ! $amount->isPositive()) {
            return;
        }

        $first = CarbonImmutable::instance($due)->startOfDay()->addDays((int) $afterDays + 1);
        $last = CarbonImmutable::instance($paidOn)->startOfDay();

        if ($first->greaterThan($last)) {
            return;
        }

        // The key of a replaceable model is read as the scalar it is, so the reference names this cycle and no other.
        $key = $cycle->getKey();
        $cycleKey = is_scalar($key) ? (string) $key : '';

        $this->openLumpSum($owner, $amount, $provider, $cycleKey);

        $surcharge = $this->surchargeFor($owner);
        [$minor, $unknown] = $this->accrued($amount->minorUnits, $first, $last, $surcharge);

        if ($unknown !== []) {
            Log::warning('billing: no base rate is known for days of a late payment, so they earn no interest', [
                'order' => $cycle->getKey(),
                'days' => $unknown,
            ]);
        }

        if ($minor < 1) {
            return;
        }

        $this->openOrder($owner, Money::of($minor, $amount->currency), $this->describe($owner, $amount, $first, $last, $surcharge), $provider, self::REFERENCE.$cycleKey);
    }

    /**
     * The lump sum `billing.dunning_interest.lump_sum` names, opened once for a cycle a business paid late, beside its
     * interest and whatever that comes to: § 288 (5) BGB gives a creditor 40 euros for each claim a business pays in
     * default. Nothing for any other owner, and nothing where the key names no positive amount in minor units and a
     * currency.
     */
    private function openLumpSum(Model $owner, Money $paid, string $provider, string $cycleKey): void
    {
        $lumpSum = $this->config->get('billing.dunning_interest.lump_sum');

        if (! is_array($lumpSum) || ! is_int($lumpSum['amount'] ?? null) || $lumpSum['amount'] < 1
            || ! is_string($lumpSum['currency'] ?? null) || $lumpSum['currency'] === '' || ! $this->buyers->isBusiness($owner)) {
            return;
        }

        $this->openOrder($owner, Money::of($lumpSum['amount'], $lumpSum['currency']), $this->describeLumpSum($owner, $paid), $provider, self::LUMP_SUM_REFERENCE.$cycleKey);
    }

    /**
     * An order of its own with one line, collected as default interest is and documented without tax. Its reference is
     * unique, so a second attempt to open it for the same cycle loses the insert and is told nothing.
     */
    private function openOrder(Model $owner, Money $total, string $description, string $provider, string $reference): void
    {
        try {
            BillingConnection::connection()->transaction(function () use ($owner, $total, $description, $provider, $reference): void {
                $order = Order::model()::query()->create([
                    'owner_type' => $owner->getMorphClass(),
                    'owner_id' => $owner->getKey(),
                    'provider' => $provider,
                    'total_minor' => $total->minorUnits,
                    'currency' => $total->currency,
                    'status' => OrderStatus::Open,
                    'reference' => $reference,
                ]);

                OrderItem::model()::query()->create([
                    'order_id' => $order->id,
                    'description' => $description,
                    'unit_price_minor' => $total->minorUnits,
                    'quantity' => 1,
                    'total_minor' => $total->minorUnits,
                    'currency' => $total->currency,
                    'type' => OrderItemType::LateInterest,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // This order of the cycle is open already.
        }
    }

    /**
     * The line of the interest order. Where the owner names a language, it is written in that language, with the
     * amount, the days and the surcharge as a reader of that language writes them, so it reads like the rest of the
     * invoice it lands on. Where the owner names none, it keeps the English form it has always had.
     */
    private function describe(Model $owner, Money $amount, CarbonImmutable $first, CarbonImmutable $last, float $surcharge): string
    {
        $points = rtrim(rtrim(number_format($surcharge, 2, '.', ''), '0'), '.');
        $locale = $this->languageOf($owner);

        if ($locale === null) {
            return sprintf(
                'Interest on the late payment of %s for the days from %s to %s, at %s percentage points above the base rate',
                $amount->format(),
                $first->toDateString(),
                $last->toDateString(),
                $points,
            );
        }

        $decimals = str_contains($points, '.') ? strlen($points) - strpos($points, '.') - 1 : 0;

        return (string) Lang::get('billing::invoice.late_interest', [
            'amount' => LocalizedMoney::format($amount, $locale),
            'from' => $first->settings(['locale' => $locale])->isoFormat('L'),
            'to' => $last->settings(['locale' => $locale])->isoFormat('L'),
            'points' => LocalizedNumber::format($surcharge, $decimals, $locale),
        ], $locale);
    }

    /** The line of the lump sum, naming the payment it is owed for, in the owner's language as the interest line is. */
    private function describeLumpSum(Model $owner, Money $paid): string
    {
        $locale = $this->languageOf($owner);

        if ($locale === null) {
            return sprintf('Lump sum for the late payment of %s', $paid->format());
        }

        return (string) Lang::get('billing::invoice.late_payment_lump_sum', ['amount' => LocalizedMoney::format($paid, $locale)], $locale);
    }

    /** The language the owner's model names through `HasLocalePreference`, or null where it names none. */
    private function languageOf(Model $owner): ?string
    {
        $locale = $owner instanceof HasLocalePreference ? $owner->preferredLocale() : null;

        return is_string($locale) && $locale !== '' ? $locale : null;
    }

    /** The surcharge over the base rate for this owner, in percentage points: the business one or the consumer one. */
    private function surchargeFor(Model $owner): float
    {
        $kind = $this->buyers->isBusiness($owner) ? 'business' : 'consumer';
        $surcharge = $this->config->get("billing.dunning_interest.surcharge.{$kind}");

        return is_numeric($surcharge) ? (float) $surcharge : 0.0;
    }

    /**
     * The interest on $minor from $first to $last, both counted, in minor units rounded half up, and the days that had
     * no known base rate.
     *
     * @return array{0: int, 1: list<string>}
     */
    private function accrued(int $minor, CarbonImmutable $first, CarbonImmutable $last, float $surcharge): array
    {
        $share = 0.0;
        $unknown = [];

        for ($day = $first; $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
            $base = $this->rates->on($day);

            if ($base === null) {
                $unknown[] = $day->toDateString();

                continue;
            }

            // A negative base rate lowers the rate, as it did from 2013 to 2022; the sum never goes below nothing.
            $share += max(0.0, $base + $surcharge) / 100 / ($day->isLeapYear() ? 366 : 365);
        }

        return [(int) round($minor * $share, 0, RoundingMode::HalfAwayFromZero), $unknown];
    }
}
