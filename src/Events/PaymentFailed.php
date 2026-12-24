<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Pushery\Billing\Contracts\IdentifiesCustomer;
use Pushery\Billing\Contracts\NamesTheOwnerType;
use Pushery\Billing\ValueObjects\Money;

/**
 * A payment attempt failed for a customer (the neutral form of a failed invoice/charge). The
 * reference is the failing invoice identifier — the dedup key the dunning-notice effect commits
 * before sending, so a redelivered failure never re-sends the notice.
 *
 * The reason is the code the payer's bank gave for a returned direct debit, such as `MD01` or `AM04`,
 * where the provider names one, and null otherwise.
 */
final readonly class PaymentFailed implements BillingDomainEvent, IdentifiesCustomer, NamesTheOwnerType
{
    public function __construct(
        public string $customerReference,
        public Money $amount,
        public string $reference,
        public ?string $reason = null,
        /** The morph class of the billable model where `customerReference` is its key, null where a provider reported the payment. */
        public ?string $ownerType = null,
    ) {}

    /**
     * Restores an event a job queued before the owner's type was named, as one that names none.
     *
     * @param  array{customerReference: string, amount: Money, reference: string, reason?: ?string, ownerType?: ?string}  $data
     */
    public function __unserialize(array $data): void
    {
        $this->customerReference = $data['customerReference'];
        $this->amount = $data['amount'];
        $this->reference = $data['reference'];
        $this->reason = $data['reason'] ?? null;
        $this->ownerType = $data['ownerType'] ?? null;
    }
}
