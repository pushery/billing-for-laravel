<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Pushery\Billing\Enums\CreditReason;
use Pushery\Billing\Models\Referral;
use Pushery\Billing\ValueObjects\CreditSource;
use Pushery\Billing\ValueObjects\Money;

/**
 * Grants a customer a reward for bringing in another customer, as credit on their balance.
 *
 * The application decides when a referral has earned its reward and how much it is, and calls grant() with
 * a record of this package that stands for the referral, usually the subscription of the customer who was
 * brought in, or with its own key for the referral where no such record exists. The reward lands on the
 * referrer's balance with the reason {@see CreditReason::ReferralReward}, and the next cycles spend it like
 * any other credit: after the invoice, which keeps its full price and tax, and never paid out.
 *
 * In tax terms the reward pays for the referral, a service the referrer renders the seller. It does not
 * reduce the price of the seller's supplies (Abschn. 10.3 Abs. 2 UStAE), so it is not a coupon. Whether the
 * referrer owes tax on that service, and whether the seller may deduct it, depends on the referrer and on
 * the invoice the referrer or the seller issues for it, which is the application's to arrange.
 */
final readonly class ReferralRewards
{
    /** The longest key of the application a referral is named by: the length of the column that keeps it. */
    private const int LONGEST_KEY = 255;

    public function __construct(private CreditLedger $ledger) {}

    /**
     * Credit the referrer once for the referral, and answer the new balance, or null when this referral was
     * already rewarded.
     *
     * The cause of every ledger movement is a row of this package, kept in an unsigned integer column, so the
     * referral is named by one as well: the subscription of the customer who was brought in is the one every
     * paying referral has. A record of the application, whose key may be a UUID, is refused here, before its
     * key reaches the column.
     *
     * A referral no row of this package stands for, because the customer who was brought in never had a
     * subscription here, is named by the application's own key for it, given as a string. The package keeps one
     * row for each such key in `billing_referrals`, found by the key's SHA-256, so two keys that differ only in
     * case stay two referrals on every engine, and the reward names that row. The row and the credit are written
     * in one transaction, so a credit that is refused leaves no row behind.
     *
     * @throws InvalidArgumentException when the referral's key is not an unsigned integer, the application's key is
     *                                  empty or longer than 255 characters, or the amount is not positive
     */
    public function grant(Model $referrer, Money $amount, CreditSource|string $referral): ?Money
    {
        if (is_string($referral)) {
            return $this->grantForKey($referrer, $amount, $referral);
        }

        if (! ctype_digit((string) $referral->id)) {
            throw new InvalidArgumentException('A referral is named by a record of this package, such as the subscription of the customer who was brought in, or by the application\'s own key for it, given as a string.');
        }

        return $this->ledger->creditOnce($referrer, $amount, CreditReason::ReferralReward, $referral);
    }

    /** The reward for a referral the application names by its own key, under the row the package keeps for that key. */
    private function grantForKey(Model $referrer, Money $amount, string $key): ?Money
    {
        $length = mb_strlen($key);

        if ($length === 0 || $length > self::LONGEST_KEY) {
            throw new InvalidArgumentException('A referral the application names by its own key needs a key of 1 to 255 characters.');
        }

        return BillingConnection::connection()->transaction(function () use ($referrer, $amount, $key): ?Money {
            $model = Referral::model();
            $row = UniqueRow::firstOrCreate($model::query(), ['fingerprint' => hash('sha256', $key)], ['reference' => $key]);

            return $this->ledger->creditOnce($referrer, $amount, CreditReason::ReferralReward, CreditSource::for($row));
        }, LockedRow::ATTEMPTS);
    }
}
