<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Pushery\Billing\Contracts\IdentifiesCustomer;
use Pushery\Billing\Contracts\NamesTheOwnerType;
use Pushery\Billing\Contracts\ReadsRefunds;
use Pushery\Billing\ValueObjects\Money;

/**
 * The refund of a payment that had paid a period a second time failed, and the queue has given up on it.
 *
 * {@see PeriodPaidTwice} named the refund when it was handed to the queue. The period stays paid twice until somebody
 * refunds the second payment, and nothing asks the provider for it again by itself.
 *
 * Where the provider refused the last attempt, `refused` is true and no money moved: each attempt reads the refunds of
 * the payment first and finds one an earlier attempt made. Rails that do not implement {@see ReadsRefunds} cannot be
 * asked, and there `refused` speaks of the last attempt alone.
 *
 * Where `refused` is false, the last attempt left open whether the refund was made: the provider gave no answer the
 * package takes for a refusal, in an outage, over a rate limit, a rejected credential or a 409, or the refunds of the
 * payment could not be read, and then none was asked for. The failed job carries the error. The provider can have
 * accepted the refund all the same, on that attempt or on an earlier one. Its dashboard shows whether it did, and a
 * second refund made without looking can pay the customer twice. {@see SecondPaymentRefunded} can have named that refund
 * already: a worker that dies on the last attempt, after the provider answered, leaves a failed job behind.
 *
 * An exception a listener throws is reported.
 */
final readonly class SecondPaymentRefundFailed implements BillingDomainEvent, IdentifiesCustomer, NamesTheOwnerType
{
    public function __construct(
        /** The key of the billable model that paid twice, or empty for a refund an earlier release handed to the queue. */
        public string $customerReference,
        /** The amount that was to be refunded. */
        public Money $amount,
        /** The payment that paid the period the second time. */
        public string $reference,
        /** The chargeback the bank reversed. */
        public string $disputeReference,
        /** Whether the provider refused the refund on the last attempt, rather than leaving it open. */
        public bool $refused,
        /** The provider's reason for the refusal, where it gave one. */
        public ?string $reason = null,
        /** The morph class of that model, or null for a refund an earlier release handed to the queue. */
        public ?string $ownerType = null,
    ) {}

    /**
     * Restores an event a job queued before the owner's type was named, as one that names none.
     *
     * @param  array{customerReference: string, amount: Money, reference: string, disputeReference: string, refused: bool, reason?: ?string, ownerType?: ?string}  $data
     */
    public function __unserialize(array $data): void
    {
        $this->customerReference = $data['customerReference'];
        $this->amount = $data['amount'];
        $this->reference = $data['reference'];
        $this->disputeReference = $data['disputeReference'];
        $this->refused = $data['refused'];
        $this->reason = $data['reason'] ?? null;
        $this->ownerType = $data['ownerType'] ?? null;
    }
}
