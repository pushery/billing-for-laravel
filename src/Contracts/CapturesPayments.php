<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

use Pushery\Billing\ValueObjects\CaptureResult;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\PaymentCancellation;

/**
 * Captures a payment the provider only authorized, in full or in part, or releases it.
 *
 * A charge made with the capture mode `manual` ends authorized, and so does a payment with Klarna, in3, Billie or
 * Riverty at Mollie: the provider holds the amount on the customer's payment method, and the money moves once the
 * payment is captured, usually when the order ships. Released instead, the hold ends and nothing moves.
 *
 * The Mollie and Stripe rails implement it, the rails of a payment account included, so the code that ships an order
 * does not need to know which provider holds the payment. It is a contract of its own rather than part of
 * PaymentRails, so a PaymentRails of your own does not have to implement it: ask with `instanceof` before calling it.
 */
interface CapturesPayments
{
    /**
     * Capture the payment, or the part of it that ships.
     *
     * A capture the provider refuses, of a payment that is not authorized or of more than it holds, comes back as a
     * failed result with the provider's own words, not as an exception. An error that says nothing about the payment,
     * such as a rejected credential, a rate limit or an outage, is thrown, so the call can be made again under the
     * same idempotency key, which makes the provider answer a repeated capture with the first one rather than capture
     * twice. The provider remembers the key for a limited time only, an hour at Mollie and a day at Stripe, so a
     * capture repeated later reads the captures of the payment first, where the rails implement {@see ReadsCaptures}.
     *
     * @param  ?Money  $amount  the part to capture, or null for the whole authorized amount
     * @param  ?string  $idempotencyKey  your own reference for this capture, a parcel's for instance
     */
    public function capture(string $paymentReference, ?Money $amount = null, ?string $idempotencyKey = null): CaptureResult;

    /**
     * End the hold, so nothing moves.
     *
     * A payment the provider keeps, one already captured for instance, comes back as a cancellation that did not
     * happen, with the provider's code and words. An error that says nothing about the payment is thrown.
     */
    public function release(string $paymentReference): PaymentCancellation;
}
