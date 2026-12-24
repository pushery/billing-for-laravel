<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Pushery\Billing\Contracts\IdentifiesCustomer;
use Pushery\Billing\Contracts\NamesTheOwnerType;
use Pushery\Billing\ValueObjects\Money;

/** A payment settled for a customer (a charge, an invoice payment, a completed one-time checkout). */
final readonly class PaymentSucceeded implements BillingDomainEvent, IdentifiesCustomer, NamesTheOwnerType
{
    public function __construct(
        public string $customerReference,
        public Money $amount,
        public string $reference,
        /** The morph class of the billable model where `customerReference` is its key, null where a provider reported the payment. */
        public ?string $ownerType = null,
    ) {}

    /**
     * Restores an event a job queued before the owner's type was named, as one that names none.
     *
     * @param  array{customerReference: string, amount: Money, reference: string, ownerType?: ?string}  $data
     */
    public function __unserialize(array $data): void
    {
        $this->customerReference = $data['customerReference'];
        $this->amount = $data['amount'];
        $this->reference = $data['reference'];
        $this->ownerType = $data['ownerType'] ?? null;
    }
}
