<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Stripe;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Pushery\Billing\Contracts\CancelsPayments;
use Pushery\Billing\Contracts\CapturesPayments;
use Pushery\Billing\Contracts\PaymentRails;
use Pushery\Billing\Contracts\ReadsCaptures;
use Pushery\Billing\Contracts\ReadsRefunds;
use Pushery\Billing\Contracts\RefundsPlatformFee;
use Pushery\Billing\Contracts\SupplyRegimeResolver;
use Pushery\Billing\Enums\CaptureStatus;
use Pushery\Billing\Enums\ChargeType;
use Pushery\Billing\Enums\FeeRefundPolicy;
use Pushery\Billing\Enums\RefundStatus;
use Pushery\Billing\Exceptions\FeeRefundPolicyNotPermitted;
use Pushery\Billing\Exceptions\MarketplaceUnsupported;
use Pushery\Billing\ValueObjects\CaptureResult;
use Pushery\Billing\ValueObjects\CaptureState;
use Pushery\Billing\ValueObjects\ChargeNarrative;
use Pushery\Billing\ValueObjects\ChargeOptions;
use Pushery\Billing\ValueObjects\ChargeResult;
use Pushery\Billing\ValueObjects\ChargeRouting;
use Pushery\Billing\ValueObjects\MandateReference;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\PaymentCancellation;
use Pushery\Billing\ValueObjects\RefundResult;
use Pushery\Billing\ValueObjects\RefundState;
use Pushery\Billing\ValueObjects\TokenizedMethod;
use RuntimeException;
use Stripe\ApplicationFee;
use Stripe\Charge;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\RateLimitException;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\StripeClient;
use Stripe\TransferReversal;
use UnexpectedValueException;

/**
 * The Stripe implementation of the lower billing layer — it moves money and stores mandates through
 * Stripe's PaymentIntent / PaymentMethod / Refund APIs, and returns only neutral value objects so the
 * engine above never touches a Stripe response.
 *
 * A card decline is a business outcome, not an error: it comes back as a failed {@see ChargeResult}.
 * Every other Stripe error (bad request, missing customer, connection failure) propagates, because it
 * signals a misconfiguration the caller must not silently treat as "the customer's card was declined".
 *
 * A charge has more than two outcomes: besides settled and declined, it may need the cardholder to
 * authenticate (3-D Secure) or be a bank debit still processing (SEPA). Those are carried out as
 * requires-action / pending on the ChargeResult, never collapsed onto "declined".
 */
final readonly class StripePaymentRails implements CancelsPayments, CapturesPayments, PaymentRails, ReadsCaptures, ReadsRefunds, RefundsPlatformFee
{
    /**
     * A PaymentIntent's `description` carries 1000 characters — four times Mollie's field.
     *
     * The two limits stay separate rather than collapsing onto the smaller one: a shared limit would trim
     * every Stripe description to Mollie's length for no reason other than that Mollie also exists.
     */
    public const int DESCRIPTION_LIMIT = 1000;

    /** The metadata key on a fee refund that names the refund it was made for. */
    public const string FEE_REFUND_KEY = 'billing_refund';

    /**
     * @param  StripeCheckoutCharge|null  $checkout  Stripe's checkout page, which a payment account opens for a charge
     *                                               that names no payment method; without it such a charge is a
     *                                               payment intent like any other
     */
    public function __construct(
        private StripeClient $stripe,
        private Repository $config,
        private SupplyRegimeResolver $regimes,
        private ?StripeCheckoutCharge $checkout = null,
    ) {}

    public function charge(Money $amount, string $token, ?string $idempotencyKey = null, ?ChargeRouting $routing = null, ?ChargeNarrative $narrative = null, ?ChargeOptions $options = null): ChargeResult
    {
        // A payment account's charge without a payment method goes to Stripe's checkout page, where the customer
        // picks one, as on Mollie's.
        if ($token === '' && $this->checkout instanceof StripeCheckoutCharge) {
            return $this->checkout->charge($amount, $idempotencyKey, $narrative, $options);
        }

        $params = $this->routed([
            'amount' => StripeAmount::of($amount),
            'currency' => strtolower($amount->currency),
            'payment_method' => $token,
            'confirm' => true,
            'off_session' => false,
            ...$this->returnPath($options?->returnUrl),
        ], $amount, $routing);

        return $this->settle(
            // The SDK's generated param shape cannot express a payload assembled at runtime: the routing keys
            // are present or absent depending on the charge type, and an unrouted payment must carry neither.
            // The payload is a valid PaymentIntent request either way.
            // @phpstan-ignore argument.type (the SDK's generated shape cannot express a payload assembled at run time)
            fn (): PaymentIntent => $this->stripe->paymentIntents->create($this->traced($params, $idempotencyKey, $narrative, $options instanceof ChargeOptions ? $options->metadata : []), $this->options($idempotencyKey)),
            $amount,
            $routing,
        );
    }

    /**
     * Where Stripe sends the customer after a step that leaves the page, for a charge confirmed on-session.
     *
     * A PaymentIntent enables automatic payment methods by default, and confirming one on-session needs a
     * `return_url` unless redirects are ruled out. The return address of the charge's options comes first, then
     * `billing.stripe.return_url`, so a method that leaves the page can come back to it. Without either,
     * redirects are ruled out: a card that needs no redirect confirms, and one that does comes back as
     * requires-action, as before.
     *
     * @return array{return_url: string}|array{automatic_payment_methods: array{enabled: true, allow_redirects: 'never'}}
     */
    private function returnPath(?string $asked = null): array
    {
        $url = $asked ?? $this->config->get('billing.stripe.return_url');

        return is_string($url) && $url !== ''
            ? ['return_url' => $url]
            : ['automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']];
    }

    public function createMandate(string $customerReference, string $token): MandateReference
    {
        $method = $this->stripe->paymentMethods->attach($token, ['customer' => $customerReference]);

        return new MandateReference(
            id: $method->id,
            method: $method->type,
            reusable: $this->isReusable($method->type),
            customerReference: $customerReference,
        );
    }

    public function tokenize(string $paymentData): TokenizedMethod
    {
        $method = $this->stripe->paymentMethods->retrieve($paymentData);

        // A non-card method carries no `card` hash. The `??` uses Stripe's
        // notice-free __isset, so reading a card-less method neither warns nor
        // fabricates a brand/last4.
        $card = $method->card ?? null;

        return new TokenizedMethod(
            token: $method->id,
            offSessionCapable: $this->isReusable($method->type),
            brand: $card?->brand,
            last4: $card?->last4,
        );
    }

    /**
     * Charge a stored mandate off-session (merchant-initiated). The mandate id is the Stripe
     * payment-method reference {@see createMandate()} attached to the customer; Stripe resolves the
     * customer from the attached method, and `off_session: true` flags the absent-cardholder intent so
     * the correct SCA exemption is requested.
     */
    public function offSessionCharge(Money $amount, MandateReference $mandate, ?string $idempotencyKey = null, ?ChargeRouting $routing = null, ?ChargeNarrative $narrative = null): ChargeResult
    {
        $customer = $mandate->customerReference;
        $options = $this->options($idempotencyKey);

        // Stripe needs the customer to charge a stored payment method off-session; a mandate created
        // by createMandate() carries it. Without it, fall back to a payment-method-only intent.
        $params = $this->routed(
            $customer !== null
                ? [
                    'amount' => StripeAmount::of($amount),
                    'currency' => strtolower($amount->currency),
                    'payment_method' => $mandate->id,
                    'confirm' => true,
                    'off_session' => true,
                    'customer' => $customer,
                ]
                : [
                    'amount' => StripeAmount::of($amount),
                    'currency' => strtolower($amount->currency),
                    'payment_method' => $mandate->id,
                    'confirm' => true,
                    'off_session' => true,
                ],
            $amount,
            $routing,
        );

        return $this->settle(
            // The SDK's generated param shape cannot express a payload assembled at runtime: the routing keys
            // are present or absent depending on the charge type, and an unrouted payment must carry neither.
            // The payload is a valid PaymentIntent request either way.
            // @phpstan-ignore argument.type (the SDK's generated shape cannot express a payload assembled at run time)
            fn (): PaymentIntent => $this->stripe->paymentIntents->create($this->traced($params, $idempotencyKey, $narrative), $options),
            $amount,
            $routing,
        );
    }

    public function refund(string $chargeReference, Money $amount, ?string $idempotencyKey = null, ?ChargeRouting $routing = null): RefundResult
    {
        $params = ['payment_intent' => $this->paymentIntentFor($chargeReference), 'amount' => StripeAmount::of($amount)];

        // The key goes into the refund's metadata as well as into its idempotency key. Stripe forgets an idempotency
        // key after a day; the metadata stays with the refund, and refundsOf() reads the key back from it.
        if ($idempotencyKey !== null) {
            $params['metadata'] = ['billing_reference' => $idempotencyKey];
        }

        // The flag only means something on a destination charge, where the transfer is part of the payment
        // and the provider can unwind both together. On a separate transfer the money moved in its own call,
        // and refunding the payment does not touch it — the flag is accepted and does nothing.
        //
        // Setting it anyway would be worse than omitting it. A no-op flag reads as "the reversal is handled"
        // to everyone who looks, while the merchant keeps their share and the platform refunds the buyer out
        // of its own money. The gap has to be visible, so the lane that cannot reverse here says nothing
        // rather than something untrue — and `reversedTransferReference` comes back null, which is the
        // honest answer a caller can act on.
        //
        // Note also what the flag does when it does apply: it reverses proportionally. That is the number
        // ClawbackCalculator exists to disprove — with any fixed fee component, a partial refund owes more
        // than the proportional share, forever, and both figures look reasonable. Reversing explicitly with
        // the calculated amount is the separate-transfer lane's job.
        if ($routing instanceof ChargeRouting && $routing->type === ChargeType::Destination) {
            $params['reverse_transfer'] = true;

            // The value here follows the configured policy, and it did not use to. It was the constant
            // `false` — meaning "the platform keeps its fee" — while the shipped default of
            // `billing.marketplace.fee.refund_policy` says `refund`, and a go-live checkpoint reads that key
            // and refuses `retain` under a commission chain. So the package validated a setting nothing
            // obeyed, and then did the opposite of it on every refund.
            //
            // The reason the checkpoint refuses is the reason this has to follow it: keeping a fee
            // presupposes a document the platform issued the merchant for a service. A commission chain has
            // none — the platform buys and resells, and unwinding the sale unwinds both supplies. Money kept
            // afterwards sits on no supply at all, which is turnover on a tax return with nothing behind it.
            //
            // A caller that gives the fee back itself is not asked to share it out here. The provider would give back
            // a share of the fee as it was first withheld, while the ledger books the fee recomputed on what remains,
            // and the two part on a fee with a fixed part and on one corrected after the payment. The policy is
            // still read, so a retained fee under a commission chain is refused the same either way.
            $params['refund_application_fee'] = $this->feeRefundPolicy()->refundsPlatformFee() && ! $routing->feeRefundedByCaller;

            // Without this the provider answers with the reversal's ID and nothing else, so the amount that
            // came back is unknowable from the response — and a caller that needs it would have to either
            // make a second call or infer it from the refund total. The inference is the trap: it is right
            // only while the fee is a pure percentage, and silently short on any fee with a fixed part.
            //
            // Expanding costs no extra round trip, and it is asked for only on the lane that can actually
            // reverse. An unrouted refund's payload stays byte-for-byte what it has always been.
            $params['expand'] = ['transfer_reversal'];
        }

        try {
            $refund = $this->stripe->refunds->create($params, $this->options($idempotencyKey));
        } catch (RateLimitException $rateLimited) {
            // A 429 says nothing about the refund. It lands in the clause below only because the SDK makes it a
            // subclass of InvalidRequestException, and filed there it would read as a refusal. It travels.
            throw $rateLimited;
        } catch (InvalidRequestException $refusal) {
            // Stripe refused this refund, such as one that is already refunded or asks for more than is left. That
            // is an answer, and it comes back as one with Stripe's code and words. Every other Stripe error says
            // nothing about the refund and travels.
            return new RefundResult(
                successful: false,
                reference: '',
                amount: $amount,
                failureCode: $refusal->getStripeCode(),
                failureMessage: $refusal->getMessage(),
            );
        }

        // Stripe makes a refund `pending`, `requires_action` or `succeeded`, and it pays out from each of them without the
        // merchant: the refund of a bank transfer waits in `requires_action` until the customer names a bank account.
        // Only `failed` and `canceled` end it, as refundsOf() reads them, and a refund reported as failed would invite
        // a second one.
        $successful = ! in_array($refund->status, ['failed', 'canceled'], true);

        return new RefundResult(
            successful: $successful,
            reference: $refund->id,
            amount: $amount,
            // The provider's own reference for the reversal, never a flag set from our intent — a refund
            // reporting a reversal that did not happen is the failure this whole path exists to prevent.
            reversedTransferReference: $this->transferReversalOf($refund),
            // Read off the reversal the provider made, not off the refund we asked for. The two differ on
            // every partial reversal, and the difference is money owed in one direction or the other.
            transferReversed: $this->transferReversedIn($refund),
            // Deliberately absent here: see the field's own documentation. This lane can only learn the fee
            // refund as a cumulative total on the ApplicationFee, which is not this refund's figure once a
            // second partial refund exists — and a number that is right until it is not is worse
            // than none at all.
            failureCode: $successful ? null : $refund->failure_reason ?? $refund->status,
        );
    }

    /**
     * Cancel a payment the customer has not completed, on the account the rails charge for.
     *
     * A charge on Stripe's checkout page is a Checkout Session, `cs_…`, and canceling it expires the session: the
     * customer can no longer pay on its page, and the account's webhook reports `checkout.session.expired`. Stripe
     * expires a session only while it is open. Every other reference is a payment intent, which Stripe cancels while
     * it waits for a method, a confirmation, an action or a capture. A session or an intent Stripe keeps, because it
     * is paid or already over, comes back as a cancellation that did not happen, with Stripe's code and words, and so
     * does an id Stripe does not know. A refusal that says nothing about the payment (a key Stripe does not accept, a
     * rate limit, an outage) travels, as a refund's does.
     */
    public function cancel(string $paymentReference): PaymentCancellation
    {
        $session = str_starts_with($paymentReference, 'cs_');

        try {
            $status = $session
                ? $this->stripe->checkout->sessions->expire($paymentReference)->status
                : $this->stripe->paymentIntents->cancel($paymentReference)->status;
        } catch (RateLimitException $rateLimited) {
            // A 429 is a subclass of InvalidRequestException in the SDK, and says nothing about the payment.
            throw $rateLimited;
        } catch (InvalidRequestException $refusal) {
            return new PaymentCancellation(
                paymentReference: $paymentReference,
                canceled: false,
                failureCode: $refusal->getStripeCode() ?? (string) $refusal->getHttpStatus(),
                failureMessage: $refusal->getMessage(),
            );
        }

        return $status === ($session ? 'expired' : 'canceled')
            ? new PaymentCancellation($paymentReference, canceled: true)
            : new PaymentCancellation($paymentReference, canceled: false, failureCode: $status);
    }

    /**
     * Capture a payment Stripe only authorized, in full or in part, on the account the rails charge for.
     *
     * The reference is the one the charge returned: a Checkout Session, whose payment intent is read first, or the
     * payment intent itself. Stripe captures a payment once, so a capture of a part releases the rest, and a capture
     * repeated after the idempotency key ran out is refused rather than made twice. What Stripe refuses comes back
     * with Stripe's code and words, and an error that says nothing about the payment travels.
     */
    public function capture(string $paymentReference, ?Money $amount = null, ?string $idempotencyKey = null): CaptureResult
    {
        try {
            $intentReference = $this->intentHeldBy($paymentReference);

            if ($intentReference === null) {
                return new CaptureResult(
                    successful: false,
                    reference: '',
                    amount: $amount,
                    failureCode: 'no_payment_intent',
                    failureMessage: "The Checkout Session `{$paymentReference}` has no payment to capture yet.",
                );
            }

            $intent = $this->stripe->paymentIntents->capture(
                $intentReference,
                $amount instanceof Money ? ['amount_to_capture' => StripeAmount::of($amount)] : [],
                $this->options($idempotencyKey),
            );
        } catch (RateLimitException $rateLimited) {
            // A 429 is an InvalidRequestException as well, and it answers nothing about the payment.
            throw $rateLimited;
        } catch (ApiErrorException $refusal) {
            if (! $this->refusesThePayment($refusal)) {
                throw $refusal;
            }

            return new CaptureResult(
                successful: false,
                reference: '',
                amount: $amount,
                failureCode: $this->refusalCodeOf($refusal),
                failureMessage: $refusal->getMessage(),
            );
        }

        $received = $this->receivedOf($intent);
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
     * End the hold of a payment Stripe only authorized, so nothing moves.
     *
     * A payment Stripe has already captured, or one it keeps for another reason, comes back as not released, with
     * Stripe's code and words. A Checkout Session whose customer has not paid holds no payment yet, and cancel()
     * ends it instead, by expiring it.
     */
    public function release(string $paymentReference): PaymentCancellation
    {
        try {
            $intentReference = $this->intentHeldBy($paymentReference);

            if ($intentReference === null) {
                return new PaymentCancellation(
                    $paymentReference,
                    canceled: false,
                    failureCode: 'no_payment_intent',
                    failureMessage: "The Checkout Session `{$paymentReference}` holds no payment yet; cancel it instead, which expires it.",
                );
            }

            $intent = $this->stripe->paymentIntents->cancel($intentReference);
        } catch (RateLimitException $rateLimited) {
            // A 429 is an InvalidRequestException as well, and it answers nothing about the payment.
            throw $rateLimited;
        } catch (ApiErrorException $refusal) {
            if (! $this->refusesThePayment($refusal)) {
                throw $refusal;
            }

            return new PaymentCancellation(
                $paymentReference,
                canceled: false,
                failureCode: $this->refusalCodeOf($refusal),
                failureMessage: $refusal->getMessage(),
            );
        }

        $released = $intent->status === PaymentIntent::STATUS_CANCELED;

        return new PaymentCancellation($paymentReference, canceled: $released, failureCode: $released ? null : $intent->status);
    }

    /**
     * Gives back part of the application fee on a destination payment, after the refund was made without it.
     *
     * The refund key goes into the fee refund's metadata as well as into its idempotency key. Stripe forgets an
     * idempotency key after a day, and a retry after that would give the fee back a second time; the metadata stays,
     * so a fee refund already made for the key is found and reported instead of made again.
     *
     * A fee or a fee refund whose amounts the package cannot read is refused rather than read as nothing to give back
     * or as a figure Stripe did not state.
     *
     * @throws UnexpectedValueException where Stripe states the fee or a fee refund in a way the package cannot read
     */
    public function refundPlatformFee(string $chargeReference, Money $amount, string $refundKey): ?Money
    {
        $intent = $this->stripe->paymentIntents->retrieve($this->paymentIntentFor($chargeReference), ['expand' => ['latest_charge.application_fee']]);
        $charge = $intent->latest_charge ?? null;
        $fee = $charge instanceof Charge ? ($charge->application_fee ?? null) : null;

        if (! $fee instanceof ApplicationFee) {
            return null;
        }

        foreach ($this->stripe->applicationFees->allRefunds($fee->id, ['limit' => 100])->autoPagingIterator() as $made) {
            if (($made->metadata[self::FEE_REFUND_KEY] ?? null) === $refundKey) {
                return $this->statedMoney($made['amount'] ?? null, $made['currency'] ?? null)
                    ?? throw new UnexpectedValueException("Stripe answered fee refund {$made->id} without an amount and a currency the package can read.");
            }
        }

        $held = $fee['amount'] ?? null;
        // A refunded figure the fee leaves out counts as none; one it states has to be a whole number.
        $givenBack = $fee['amount_refunded'] ?? 0;

        if (! is_int($held) || ! is_int($givenBack)) {
            throw new UnexpectedValueException("Stripe answered application fee {$fee->id} without an amount and an amount refunded the package can read.");
        }

        // Never more than the fee still holds. Stripe refuses more, and the refusal would take the part that can
        // come back down with it.
        $give = min(StripeAmount::of($amount), $held - $givenBack);

        if ($give <= 0) {
            return new Money(0, $amount->currency);
        }

        $refund = $this->stripe->applicationFees->createRefund(
            $fee->id,
            ['amount' => $give, 'metadata' => [self::FEE_REFUND_KEY => $refundKey]],
            ['idempotency_key' => 'fee-refund:'.$refundKey],
        );

        return $this->statedMoney($refund['amount'] ?? null, $refund['currency'] ?? null)
            ?? throw new UnexpectedValueException("Stripe answered fee refund {$refund->id} without an amount and a currency the package can read.");
    }

    /**
     * Every refund Stripe holds for the payment, read through all its pages, each with the moment Stripe names for it,
     * its `created`.
     *
     * `succeeded` reads as refunded, `failed` and `canceled` as they are, and `pending` and `requires_action` as
     * pending. A status Stripe adds later reads as unknown, with Stripe's word beside it, and stands: a refund that may
     * still pay out is not one to make a second time. A refund whose amount or currency cannot be read has no amount
     * and stays in the list, so it does not end the reading of the refunds beside it.
     *
     * @return list<RefundState>
     */
    public function refundsOf(string $chargeReference): array
    {
        $states = [];

        foreach ($this->stripe->refunds->all(['payment_intent' => $this->paymentIntentFor($chargeReference), 'limit' => 100])->autoPagingIterator() as $refund) {
            $key = $refund->metadata['billing_reference'] ?? null;
            $created = $refund['created'] ?? null;

            $states[] = new RefundState(
                reference: $refund->id,
                key: is_string($key) && $key !== '' ? $key : null,
                status: match ($refund->status) {
                    'pending', 'requires_action' => RefundStatus::Pending,
                    'succeeded' => RefundStatus::Refunded,
                    'failed' => RefundStatus::Failed,
                    'canceled' => RefundStatus::Canceled,
                    default => RefundStatus::Unknown,
                },
                amount: $this->statedMoney($refund['amount'] ?? null, $refund['currency'] ?? null),
                madeAt: is_int($created) ? CarbonImmutable::createFromTimestamp($created, 'UTC') : null,
                providerStatus: is_string($refund->status) && $refund->status !== '' ? $refund->status : null,
            );
        }

        return $states;
    }

    /**
     * What is left to refund of the payment: what Stripe captured of its charge, less what it refunded. Null while
     * the payment has no paid charge. A charge whose paid flag, amounts or currency cannot be read is refused rather
     * than read as unpaid or as nothing left to refund, which would send a refund to nothing.
     *
     * @throws UnexpectedValueException where Stripe states the charge in a way the package cannot read
     */
    public function refundableOf(string $chargeReference): ?Money
    {
        $intent = $this->stripe->paymentIntents->retrieve($this->paymentIntentFor($chargeReference), ['expand' => ['latest_charge']]);
        $charge = $intent->latest_charge ?? null;

        if (! $charge instanceof Charge) {
            return null;
        }

        $paid = $charge['paid'] ?? null;

        if (! is_bool($paid)) {
            throw new UnexpectedValueException("Stripe answered charge {$charge->id} without a paid flag the package can read.");
        }

        if (! $paid) {
            return null;
        }

        $captured = $charge['amount_captured'] ?? null;
        $refunded = $charge['amount_refunded'] ?? null;
        $left = is_int($captured) && is_int($refunded) ? $this->statedMoney(max(0, $captured - $refunded), $charge['currency'] ?? null) : null;

        if (! $left instanceof Money) {
            throw new UnexpectedValueException("Stripe answered charge {$charge->id} without an amount captured, an amount refunded and a currency the package can read.");
        }

        return $left;
    }

    /**
     * The capture of the payment as Stripe holds it: what Stripe received of the payment, and nothing while it only
     * holds the amount, after the hold was released, or for a Checkout Session the customer has not paid.
     *
     * Stripe captures a payment once and keeps no record of the capture apart from the payment, so the list holds one
     * capture at most, with no key and no moment: the payment names when it was created, not when it was captured. A
     * capture repeated after the idempotency key ran out is refused by Stripe rather than made a second time.
     *
     * @return list<CaptureState>
     */
    public function capturesOf(string $paymentReference): array
    {
        $intentReference = $this->intentHeldBy($paymentReference);

        if ($intentReference === null) {
            return [];
        }

        $intent = $this->stripe->paymentIntents->retrieve($intentReference);
        $received = $this->receivedOf($intent);

        if (! $received instanceof Money) {
            return [];
        }

        return [new CaptureState(
            reference: $intent->id,
            key: null,
            status: $intent->status === PaymentIntent::STATUS_SUCCEEDED ? CaptureStatus::Succeeded : CaptureStatus::Pending,
            amount: $received,
        )];
    }

    /**
     * The payment intent a refund has to name for this charge reference.
     *
     * A reference is usually the intent itself: the one-time lanes record the PaymentIntent they created. A
     * routed subscription cycle is recorded under its invoice instead, because one invoice is exactly one
     * cycle and that is what keeps a second payment of the same subscription from landing on the first
     * cycle's ledger row. The refund API takes no invoice, so sending the ledger's reference as it stands
     * asked Stripe to refund a payment intent called `in_…`, and a support refund or a withdrawal of a
     * creator subscription never reached the buyer.
     *
     * An invoice with no payment behind it has nothing to refund against, and that refuses loudly rather
     * than sending a request that cannot succeed.
     */
    private function paymentIntentFor(string $chargeReference): string
    {
        if (! str_starts_with($chargeReference, 'in_')) {
            return $chargeReference;
        }

        $intent = StripeInvoicePayments::intentIdOf(
            $this->stripe->invoices->retrieve($chargeReference, ['expand' => ['payments']])->toArray(),
        );

        if ($intent === null) {
            throw new RuntimeException("Stripe names no payment behind invoice {$chargeReference}, so there is nothing to refund it against.");
        }

        return $intent;
    }

    /**
     * The payment intent a reference holds: a Checkout Session's own once its customer has paid, null before that.
     * Every other reference is the payment intent itself.
     */
    private function intentHeldBy(string $reference): ?string
    {
        if (! str_starts_with($reference, 'cs_')) {
            return $reference;
        }

        $intent = $this->stripe->checkout->sessions->retrieve($reference)->payment_intent;

        if ($intent instanceof PaymentIntent) {
            return $intent->id;
        }

        return is_string($intent) && $intent !== '' ? $intent : null;
    }

    /** What the customer was charged, where the intent says it. */
    private function receivedOf(PaymentIntent $intent): ?Money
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
     * An amount in Stripe's smallest unit and its currency as an object states them, or null where either cannot be
     * read: an amount that is no whole number, or a currency the package cannot make money of.
     *
     * @param  mixed  $amount  the field as Stripe's object hands it over, whose type this method is the one to check
     * @param  mixed  $currency  the field as Stripe's object hands it over, whose type this method is the one to check
     */
    private function statedMoney(mixed $amount, mixed $currency): ?Money
    {
        if (! is_int($amount) || ! is_string($currency)) {
            return null;
        }

        try {
            return new Money($amount, strtoupper($currency));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Whether Stripe refused the request for this payment, rather than failing to answer or refusing the account. A 409
     * is no refusal: Stripe gives it while another request, one under the same key for instance, is still running.
     */
    private function refusesThePayment(ApiErrorException $error): bool
    {
        $status = $error->getHttpStatus();

        return is_int($status) && $status >= 400 && $status < 500 && ! in_array($status, [401, 403, 409, 429], true);
    }

    /** Stripe's code for a refusal, or its HTTP status where it names none. */
    private function refusalCodeOf(ApiErrorException $error): string
    {
        $code = $error->getStripeCode();

        return is_string($code) && $code !== '' ? $code : (string) $error->getHttpStatus();
    }

    /**
     * Add the routing fields to a PaymentIntent, or return it untouched.
     *
     * Untouched is load-bearing. An unrouted payment must reach the provider with exactly the fields it
     * has always reached it with — not the same fields plus nulls, which would still be a change in what
     * the provider is told and could still move behavior under a single seller who asked for nothing.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function routed(array $params, Money $amount, ?ChargeRouting $routing): array
    {
        if (! $routing instanceof ChargeRouting) {
            return $params;
        }

        $routing->assertFitsWithin($amount);

        if ($routing->type === ChargeType::Destination) {
            $params['transfer_data'] = ['destination' => $routing->destination->accountId];
            $params['application_fee_amount'] = StripeAmount::of($routing->applicationFee);
        }

        // A separate transfer moves the merchant's share after the payment settles, so the intent itself
        // correctly carries no destination — the platform is the merchant of record and takes the whole
        // amount. That much is right. What these rails cannot do is the second half: the later call that
        // actually moves the share.
        //
        // That call exists — `MovesMerchantShare`, implemented by `StripeMerchantTransfers`, which binds the
        // transfer to the funding charge via `source_transaction`. It can be made only after the payment has
        // actually succeeded, which is after this method has returned. So the rails refuse — not because the
        // capability is missing, but because it is not theirs to reach.
        //
        // So the routing is refused rather than half-served. Accepting it would settle the entire payment
        // on the platform account and never pay the merchant, and every signal would look healthy — a
        // successful ChargeResult, no exception, and a null transfer reference indistinguishable from one
        // that is still settling. This package tells driver authors exactly what to do here ("a driver
        // that cannot serve a routing must throw, never no-op"), and the shipped driver has to hold to it
        // first. It is also the DEFAULT charge type, so silence would be the ordinary case, not the edge.
        if ($routing->type === ChargeType::SeparateTransfer) {
            throw MarketplaceUnsupported::separateTransferNeedsRoutedPayment();
        }

        if ($routing->onBehalfOf) {
            $params['on_behalf_of'] = $routing->destination->accountId;
        }

        return $params;
    }

    /**
     * The provider's reference for the transfer that carried the merchant's share, when it exists yet.
     *
     * On a destination charge the transfer is created when the payment settles, so an intent that still
     * needs authentication has none. Absent is therefore a stage rather than a fault, and reporting it as
     * an empty string would make a caller believe a transfer happened and was unnamed.
     *
     * That reading holds only for a destination charge. On a separate transfer the provider creates nothing
     * on its own — the platform takes the whole payment and the merchant's share is moved by a later call,
     * which these rails do not make. `RoutedPayment` does, through `MovesMerchantShare`, once the payment
     * has actually succeeded; that is why this lane refuses the routing rather than returning a null a
     * caller would read as "settling". Null there is permanent, not pending.
     */
    private function transferOf(PaymentIntent $intent): ?string
    {
        $charge = $intent->latest_charge ?? null;

        if (! $charge instanceof Charge) {
            return null;
        }

        $transfer = $charge->transfer ?? null;

        return is_string($transfer) && $transfer !== '' ? $transfer : null;
    }

    /**
     * The provider's reference for a reversal on a refund, when it made one.
     *
     * Both shapes have to be read, and that is not defensive coding. The field is an id until something asks
     * for it expanded, and the refund path now does exactly that on the lane that can reverse — so reading
     * only the string would return null on the one lane where a reversal actually happens, while the
     * unexpanded lanes kept working.
     */
    private function transferReversalOf(Refund $refund): ?string
    {
        $reversal = $refund->transfer_reversal ?? null;

        if ($reversal instanceof TransferReversal) {
            return $reversal->id === '' ? null : $reversal->id;
        }

        return is_string($reversal) && $reversal !== '' ? $reversal : null;
    }

    /**
     * The amount the provider actually reversed, when it says so.
     *
     * Only an expanded reversal carries the figure. A bare id means the amount was not reported, which is
     * null rather than a number derived from the refund — see {@see RefundResult::$transferReversed}.
     */
    private function transferReversedIn(Refund $refund): ?Money
    {
        $reversal = $refund->transfer_reversal ?? null;

        if (! $reversal instanceof TransferReversal) {
            return null;
        }

        $currency = $reversal->currency ?? null;

        if (! is_string($currency) || $currency === '') {
            return null;
        }

        // The provider speaks lowercase currency codes; Money holds ISO-4217, which is upper case.
        return new Money($reversal->amount, strtoupper($currency));
    }

    /**
     * Run a PaymentIntent creation and translate the outcome to a neutral ChargeResult. A card decline
     * (the one recoverable business outcome) is caught and returned as a failure; any other Stripe
     * error propagates.
     *
     * @param  callable(): PaymentIntent  $create
     */
    private function settle(callable $create, Money $amount, ?ChargeRouting $routing = null): ChargeResult
    {
        try {
            $intent = $create();
        } catch (CardException $e) {
            return new ChargeResult(
                successful: false,
                reference: '',
                amount: $amount,
                failureReason: $e->getMessage(),
            );
        }

        return $this->outcomeFor($intent, $amount, $routing);
    }

    /**
     * Translate a PaymentIntent status onto the neutral outcome. Three of these are not declines:
     * `succeeded` is settled money; `requires_action` needs the cardholder to authenticate (3-D Secure),
     * so the client secret is carried out for the front end to confirm against; `processing` is a bank
     * debit (SEPA) still in flight. Everything else — a canceled or requires_payment_method intent — is a
     * genuine failure. Reporting an authentication or a pending debit as a decline is how a good European
     * payment gets counted as a loss.
     */
    private function outcomeFor(PaymentIntent $intent, Money $amount, ?ChargeRouting $routing = null): ChargeResult
    {
        $split = $routing instanceof ChargeRouting
            ? [
                'transferReference' => $this->transferOf($intent),
                'applicationFee' => $routing->applicationFee,
                'destination' => $routing->destination->accountId,
            ]
            : ['transferReference' => null, 'applicationFee' => null, 'destination' => null];
        $values = $intent->toArray();
        $method = StripeBankTransfer::methodOf($values);

        return match ($intent->status) {
            'succeeded' => new ChargeResult(
                successful: true,
                reference: $intent->id,
                amount: $amount,
                transferReference: $split['transferReference'],
                applicationFee: $split['applicationFee'],
                destination: $split['destination'],
                paymentMethod: $method,
            ),
            // A bank transfer waits here as well, for the customer's money rather than an authentication, and names the
            // account and the reference to pay with.
            'requires_action', 'requires_confirmation' => new ChargeResult(
                successful: false,
                reference: $intent->id,
                amount: $amount,
                failureReason: $intent->status,
                requiresAction: true,
                clientSecret: is_string($intent->client_secret) ? $intent->client_secret : null,
                paymentMethod: $method,
                paymentInstructions: StripeBankTransfer::instructions($values),
            ),
            'processing' => new ChargeResult(
                successful: false,
                reference: $intent->id,
                amount: $amount,
                failureReason: $intent->status,
                pending: true,
                paymentMethod: $method,
            ),
            default => new ChargeResult(
                successful: false,
                reference: $intent->id,
                amount: $amount,
                failureReason: $intent->status,
                paymentMethod: $method,
            ),
        };
    }

    /**
     * Stamp the caller's reference onto the payment itself, so it can be found again afterwards.
     *
     * The idempotency key already travels with every charge — but only as a request option, which Stripe
     * uses to collapse a retry and then does not expose: there is no API that finds a payment by the key it
     * was created with. So a charge this package made could not be traced back to the cycle that made it by
     * anything other than amount and timestamp, which is guessing.
     *
     * That cost is not hypothetical. It is why a cycle whose claim was abandoned cannot be resumed
     * automatically: nothing — not this process, and not a person in the dashboard — can answer whether the
     * attempt that died mid-call left a payment behind. It is also the blind spot in every support question
     * that starts "what was this charge for".
     *
     * Metadata rather than the description: the description is shown to the customer, and an internal
     * reference is not something to put in front of them.
     *
     * The description is the other half of the same field pair, and it is set here for the same reason
     * the reference is not: this is the one place both are decided, so the rule that the customer reads
     * one and never the other is visible in a single method instead of inferred from two.
     *
     * Stripe's `description` is left absent rather than set to a neutral word when no narrative is given.
     * Mollie requires the field and so has a fallback; Stripe does not, and writing `Subscription` onto
     * an intent that carries no such claim would put a word on the customer's receipt that no caller
     * chose. Absent renders as the amount alone, which is what these charges have always shown.
     *
     * A caller's metadata from the charge's options goes beside the reference, which it cannot replace.
     *
     * @param  array<array-key, mixed>  $params
     * @param  array<string, string|int>  $metadata
     * @return array<array-key, mixed>
     */
    private function traced(array $params, ?string $idempotencyKey, ?ChargeNarrative $narrative = null, array $metadata = []): array
    {
        $metadata = [...$metadata, ...($idempotencyKey === null ? [] : ['billing_reference' => $idempotencyKey])];

        if ($metadata !== []) {
            $params = [...$params, 'metadata' => $metadata];
        }

        if ($narrative instanceof ChargeNarrative) {
            return [...$params, 'description' => $narrative->statement(self::DESCRIPTION_LIMIT)];
        }

        return $params;
    }

    /**
     * The Stripe per-request options carrying the idempotency key, or empty when none is given. A
     * stable key makes a retried money-moving request collapse onto the first result rather than
     * charging or refunding twice.
     *
     * @return array{idempotency_key?: string}
     */
    private function options(?string $idempotencyKey): array
    {
        return $idempotencyKey !== null ? ['idempotency_key' => $idempotencyKey] : [];
    }

    /**
     * Whether a payment-method type can be charged off-session (stored for reuse). Single-use,
     * redirect-only methods cannot, so a mandate over them is not reusable.
     */
    private function isReusable(string $type): bool
    {
        return ! in_array($type, ['ideal', 'bancontact', 'sofort', 'p24', 'giropay', 'eps'], true);
    }

    /**
     * The fee refund policy in force, refusing one the regime does not permit.
     *
     * The preflight checkpoint asks the same question, and that is not a duplicate check. Preflight is a
     * gate: it answers once, on the day somebody runs it. The regime and the policy are both configuration
     * and both movable afterwards, so a platform that switches to a commission chain a month later passes no
     * gate at all — it just starts retaining fees that sit on no supply. A refund is where the money moves,
     * so a refund is where the question has to be answered again.
     *
     * It throws rather than falling back. Defaulting here would answer a question about somebody else's
     * money with whatever the package happens to prefer, on every refund, for as long as the misconfiguration
     * survives — and a refund that completed is not one anybody goes back to check.
     */
    private function feeRefundPolicy(): FeeRefundPolicy
    {
        $configured = $this->config->get('billing.marketplace.fee.refund_policy', 'refund');
        $policy = is_string($configured) ? FeeRefundPolicy::tryFrom($configured) : null;

        if (! $policy instanceof FeeRefundPolicy) {
            throw FeeRefundPolicyNotPermitted::unknown(is_string($configured) ? $configured : gettype($configured));
        }

        if (! $policy->permittedIn($this->regimes->resolveFor())) {
            throw FeeRefundPolicyNotPermitted::retainInCommissionChain();
        }

        return $policy;
    }
}
