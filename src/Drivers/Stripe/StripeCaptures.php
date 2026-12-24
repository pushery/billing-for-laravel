<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Stripe;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Pushery\Billing\ValueObjects\CaptureResult;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\PaymentAccount;
use Pushery\Billing\ValueObjects\PaymentCancellation;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\RateLimitException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

/**
 * Captures or releases an authorized payment of a payment account at Stripe.
 *
 * A charge made with the capture mode `manual` ends authorized: Stripe holds the amount on the customer's payment
 * method, and moves it once the payment is captured, in full or in part. A part captured releases the rest, since
 * Stripe captures a payment once. Released instead, the hold ends and nothing moves. The reference is the one the
 * charge returned: a Checkout Session, whose payment intent is read first, or the payment intent itself. What Stripe
 * refuses comes back with Stripe's code and words; an error that says nothing about the payment travels.
 */
final readonly class StripeCaptures
{
    public function __construct(private Repository $config) {}

    /**
     * The idempotency key makes Stripe answer a repeated capture with the first one for as long as it remembers the
     * key, a day. A capture repeated after that is refused, since Stripe captures a payment once.
     *
     * @param  ?Money  $amount  the part to capture, or null for the whole authorized amount
     * @param  ?string  $idempotencyKey  your own reference for this capture, a parcel's for instance
     */
    public function capture(PaymentAccount $account, string $paymentReference, ?Money $amount = null, ?string $idempotencyKey = null): CaptureResult
    {
        $client = $this->client($account);

        try {
            $intentReference = $this->intentOf($client, $paymentReference);

            if ($intentReference === null) {
                return new CaptureResult(
                    successful: false,
                    reference: '',
                    amount: $amount,
                    failureCode: 'no_payment_intent',
                    failureMessage: "The Checkout Session `{$paymentReference}` has no payment to capture yet.",
                );
            }

            $intent = $client->paymentIntents->capture(
                $intentReference,
                $amount instanceof Money ? ['amount_to_capture' => StripeAmount::of($amount)] : [],
                $idempotencyKey === null ? [] : ['idempotency_key' => $idempotencyKey],
            );
        } catch (RateLimitException $rateLimited) {
            // A 429 is an InvalidRequestException as well, and it answers nothing about the payment.
            throw $rateLimited;
        } catch (ApiErrorException $refusal) {
            if (! $this->refuses($refusal)) {
                throw $refusal;
            }

            return new CaptureResult(
                successful: false,
                reference: '',
                amount: $amount,
                failureCode: $this->codeOf($refusal),
                failureMessage: $refusal->getMessage(),
            );
        }

        $received = $this->received($intent);
        $succeeded = $intent->status === PaymentIntent::STATUS_SUCCEEDED;

        return new CaptureResult(
            successful: $succeeded,
            reference: $intent->id,
            // A capture Stripe made without an amount the package can read keeps the amount asked for, and says so
            // rather than passing the request off as what Stripe took.
            amount: $received ?? $amount,
            status: $intent->status,
            unreadable: $succeeded && ! $received instanceof Money,
        );
    }

    /**
     * End the hold of an authorized payment, so nothing moves. A payment Stripe has already captured, or one it keeps
     * for another reason, comes back as not released, with Stripe's code and words.
     */
    public function release(PaymentAccount $account, string $paymentReference): PaymentCancellation
    {
        $client = $this->client($account);

        try {
            $intentReference = $this->intentOf($client, $paymentReference);

            if ($intentReference === null) {
                return new PaymentCancellation(
                    $paymentReference,
                    canceled: false,
                    failureCode: 'no_payment_intent',
                    failureMessage: "The Checkout Session `{$paymentReference}` holds no payment yet; expire the session instead.",
                );
            }

            $intent = $client->paymentIntents->cancel($intentReference);
        } catch (RateLimitException $rateLimited) {
            // A 429 is an InvalidRequestException as well, and it answers nothing about the payment.
            throw $rateLimited;
        } catch (ApiErrorException $refusal) {
            if (! $this->refuses($refusal)) {
                throw $refusal;
            }

            return new PaymentCancellation(
                $paymentReference,
                canceled: false,
                failureCode: $this->codeOf($refusal),
                failureMessage: $refusal->getMessage(),
            );
        }

        $released = $intent->status === PaymentIntent::STATUS_CANCELED;

        return new PaymentCancellation($paymentReference, canceled: $released, failureCode: $released ? null : $intent->status);
    }

    /**
     * The payment intent a reference names: a Checkout Session's own once its customer has paid, null before that.
     */
    private function intentOf(StripeClient $client, string $reference): ?string
    {
        if (! str_starts_with($reference, 'cs_')) {
            return $reference;
        }

        $intent = $client->checkout->sessions->retrieve($reference)->payment_intent;

        if ($intent instanceof PaymentIntent) {
            return $intent->id;
        }

        return is_string($intent) && $intent !== '' ? $intent : null;
    }

    private function client(PaymentAccount $account): TimedStripeClient
    {
        $version = $this->config->get('billing.stripe.api_version');

        return StripeAccountClient::for($account, is_string($version) && $version !== '' ? $version : StripeServiceProvider::STRIPE_API_VERSION);
    }

    /** What the customer was charged, where the intent says it. */
    private function received(PaymentIntent $intent): ?Money
    {
        $amount = $intent['amount_received'] ?? null;
        $currency = $intent['currency'] ?? null;

        if (! is_int($amount) || $amount <= 0 || ! is_string($currency)) {
            return null;
        }

        try {
            return StripeAmount::toMoney($amount, $currency);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Whether Stripe refused the request for this payment, rather than failing to answer or refusing the account. A 409
     * is no refusal: Stripe gives it while another request, one under the same key for instance, is still running.
     */
    private function refuses(ApiErrorException $error): bool
    {
        $status = $error->getHttpStatus();

        return is_int($status) && $status >= 400 && $status < 500 && ! in_array($status, [401, 403, 409, 429], true);
    }

    private function codeOf(ApiErrorException $error): string
    {
        $code = $error->getStripeCode();

        return is_string($code) && $code !== '' ? $code : (string) $error->getHttpStatus();
    }
}
