<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

use Pushery\Billing\ValueObjects\CaptureState;

/**
 * Reads back the captures of a payment the provider only authorized.
 *
 * The idempotency key of {@see CapturesPayments::capture()} protects a repeated capture only for as long as the
 * provider remembers the key: an hour at Mollie, a day at Stripe. When the answer to a capture is lost, after the
 * request went out and before the response came back, a capture repeated after that window can move the money twice.
 * So before capturing again, read the payment's captures and look for the key: the Mollie rails store it with each
 * capture they make, and {@see CaptureState::$key} carries it back.
 *
 * The Mollie and Stripe rails implement it, the rails of a payment account included. It is a contract of its own
 * rather than part of PaymentRails, so a PaymentRails of your own does not have to implement it: ask with
 * `instanceof` before calling it.
 */
interface ReadsCaptures
{
    /**
     * Every capture the provider holds for the payment, whatever its status, in the order the provider lists them.
     *
     * @return list<CaptureState>
     */
    public function capturesOf(string $paymentReference): array;
}
