<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Pushery\Billing\Contracts\IdentifiesCustomer;
use Pushery\Billing\Contracts\NamesTheOwnerType;
use Pushery\Billing\ValueObjects\Money;

/**
 * A period was paid twice: the bank reversed a chargeback after the dunning had collected the period again, so the
 * payment the chargeback took back stands again beside the one that collected the period a second time.
 *
 * The second payment is refunded, up to the amount the reversal brought back, and the period stands paid by the first
 * again. This is raised when the refund is handed to the queue, by the engine of a package that bills the cycles itself.
 * {@see SecondPaymentRefunded} or {@see SecondPaymentRefundFailed} says what became of it. The second payment raised no
 * invoice of its own, so its refund credits none.
 */
final readonly class PeriodPaidTwice implements BillingDomainEvent, IdentifiesCustomer, NamesTheOwnerType
{
    public function __construct(
        /** The key of the billable model that paid twice. */
        public string $customerReference,
        /** The amount refunded. */
        public Money $amount,
        /** The payment that paid the period the second time, which is refunded. */
        public string $reference,
        /** The payment the period stands paid by. */
        public string $paidWith,
        /** The chargeback the bank reversed. */
        public string $disputeReference,
        /** The morph class of that model. Two billable models can hold the same key. */
        public ?string $ownerType = null,
    ) {}

    /**
     * Restores an event a job queued before the owner's type was named, as one that names none.
     *
     * @param  array{customerReference: string, amount: Money, reference: string, paidWith: string, disputeReference: string, ownerType?: ?string}  $data
     */
    public function __unserialize(array $data): void
    {
        $this->customerReference = $data['customerReference'];
        $this->amount = $data['amount'];
        $this->reference = $data['reference'];
        $this->paidWith = $data['paidWith'];
        $this->disputeReference = $data['disputeReference'];
        $this->ownerType = $data['ownerType'] ?? null;
    }
}
