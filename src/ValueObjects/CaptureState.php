<?php

declare(strict_types=1);

namespace Pushery\Billing\ValueObjects;

use Carbon\CarbonImmutable;
use Pushery\Billing\Contracts\ReadsCaptures;
use Pushery\Billing\Enums\CaptureStatus;

/**
 * One capture of a payment as the provider holds it now, read back through {@see ReadsCaptures}.
 */
final readonly class CaptureState
{
    public function __construct(
        /** The provider's reference for the capture, the one a {@see CaptureResult} reported when it was made. */
        public string $reference,
        /**
         * The idempotency key the capture was made under, as `capture()` stored it with the capture. Null for a
         * capture made without a key, for one made outside the package, at the provider's dashboard for instance, and
         * for every capture at Stripe, which keeps no record of a capture apart from the payment.
         */
        public ?string $key,
        public CaptureStatus $status,
        public Money $amount,
        /**
         * The moment the provider names for the capture, in UTC: Mollie's `createdAt`. Null where the provider names
         * none, and at Stripe, whose payment names when it was created rather than when it was captured.
         */
        public ?CarbonImmutable $madeAt = null,
    ) {}

    /** Whether the capture moved the money or may still move it, which a failed capture cannot. */
    public function standing(): bool
    {
        return $this->status !== CaptureStatus::Failed;
    }
}
