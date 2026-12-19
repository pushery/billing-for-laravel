<?php

declare(strict_types=1);

namespace Pushery\Billing\ValueObjects;

/**
 * The outcome of capturing an authorized payment, as the provider answered it.
 *
 * Successful means the provider accepted the capture, not that the money moved: a capture is `pending` until it
 * does, and it can still fail. Reported as failed it would invite a second capture, so an accepted one is successful
 * and its {@see self::$status} says how far it got.
 */
final readonly class CaptureResult
{
    /**
     * @param  string  $reference  the provider's id of the capture, empty where the provider refused it or its answer named no capture
     * @param  ?Money  $amount  what is being captured, null where the provider stated no amount for a refused capture of the whole payment
     * @param  ?string  $status  the capture's status at the provider in its own word, such as `pending` or `succeeded`
     * @param  ?string  $failureCode  why the provider refused, in its own terms
     * @param  ?string  $failureMessage  the provider's own words for the refusal, such as Mollie's `detail`, null where it gave none
     * @param  bool  $unreadable  whether the provider accepted the request with an answer the package could not read in full: one
     *                            that named no capture, whose reference is then empty, or a capture without an amount it took
     *                            that the package can read. The capture counts as successful as the provider says, its amount
     *                            is the one asked for, and the application reads it back under its idempotency key
     */
    public function __construct(
        public bool $successful,
        public string $reference,
        public ?Money $amount,
        public ?string $status = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        public bool $unreadable = false,
    ) {}

    public function failed(): bool
    {
        return ! $this->successful;
    }
}
