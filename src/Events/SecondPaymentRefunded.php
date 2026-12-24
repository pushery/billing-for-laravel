<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Pushery\Billing\Contracts\IdentifiesCustomer;
use Pushery\Billing\Contracts\NamesTheOwnerType;
use Pushery\Billing\ValueObjects\Money;

/**
 * The provider accepted the refund of a payment that had paid a period a second time.
 *
 * {@see PeriodPaidTwice} names the refund when it is handed to the queue, and this event brings the provider's reference
 * for it. Accepted means the money is on its way, not that it arrived. Where the refund fails later or is canceled,
 * {@see RefundFailed} carries the same reference, and the application finds the chargeback it belongs to here.
 *
 * It can come again with the same reference, because a job whose worker died after the provider answered runs again.
 * After the last attempt it does not, and {@see SecondPaymentRefundFailed} follows with `refused` false, although this
 * refund stands. An exception a listener throws is reported.
 */
final readonly class SecondPaymentRefunded implements BillingDomainEvent, IdentifiesCustomer, NamesTheOwnerType
{
    public function __construct(
        /** The key of the billable model that paid twice, or empty for a refund an earlier release handed to the queue. */
        public string $customerReference,
        /** The amount refunded. */
        public Money $amount,
        /** The payment that paid the period the second time. */
        public string $reference,
        /** The provider's own reference for the refund, or empty where its answer named none. */
        public string $refundReference,
        /** The chargeback the bank reversed. */
        public string $disputeReference,
        /** The morph class of that model, or null for a refund an earlier release handed to the queue. */
        public ?string $ownerType = null,
    ) {}

    /**
     * Restores an event a job queued before the owner's type was named, as one that names none.
     *
     * @param  array{customerReference: string, amount: Money, reference: string, refundReference: string, disputeReference: string, ownerType?: ?string}  $data
     */
    public function __unserialize(array $data): void
    {
        $this->customerReference = $data['customerReference'];
        $this->amount = $data['amount'];
        $this->reference = $data['reference'];
        $this->refundReference = $data['refundReference'];
        $this->disputeReference = $data['disputeReference'];
        $this->ownerType = $data['ownerType'] ?? null;
    }
}
