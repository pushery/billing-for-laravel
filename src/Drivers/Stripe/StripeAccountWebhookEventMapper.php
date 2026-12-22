<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Stripe;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Pushery\Billing\Contracts\NamesAnotherIdOfThePayment;
use Pushery\Billing\Contracts\WebhookEventMapper;
use Pushery\Billing\Enums\AccountPaymentStatus;
use Pushery\Billing\Enums\ChargebackOutcome;
use Pushery\Billing\Events\AccountCustomerBalanceChanged;
use Pushery\Billing\Events\AccountCustomerBalanceRefundChanged;
use Pushery\Billing\Events\AccountPaymentChanged;
use Pushery\Billing\Exceptions\AccountWebhookUnreadable;
use Pushery\Billing\ValueObjects\ChargeOptions;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\PaymentChargeback;
use Pushery\Billing\ValueObjects\PaymentInstructions;
use Pushery\Billing\Webhooks\AccountWebhooks;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Exception\RateLimitException;
use Stripe\StripeClient;

/**
 * Reports the signed events about the payments of one Stripe payment account as AccountPaymentChanged.
 *
 * Stripe signs each event, so its type says what happened. Every event about a payment names its payment intent, and
 * the intent is read back with the account's client, together with its latest charge, so the amounts and the metadata
 * are the payment's own as they stand when the event is mapped. Stripe delivers events out of the order they happened
 * in, so the intent an event about the intent carries can be older than a refund or a dispute already reported, and
 * the copy is not used. Its disputes are read with it, so the change lists each chargeback with its time, reason and
 * outcome, and what the bank holds follows from them.
 *
 * A Checkout Session the customer never paid ends without a payment intent, because Stripe creates one only when
 * the customer pays. Its expiry is reported under the session's id, the reference its charge's result named. A session
 * the customer tried to pay holds an intent, and the payment goes by that intent from then on, so the delivery of its
 * expiry is named by both.
 */
final readonly class StripeAccountWebhookEventMapper implements NamesAnotherIdOfThePayment, WebhookEventMapper
{
    /**
     * The events about a payment intent, each reported from the intent read back. A bank transfer announces itself with
     * `payment_intent.requires_action` once the customer has chosen it, and with `payment_intent.partially_funded` when
     * part of the money has arrived.
     */
    private const array INTENT_EVENTS = [
        'payment_intent.processing',
        'payment_intent.requires_action',
        'payment_intent.partially_funded',
        'payment_intent.amount_capturable_updated',
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'payment_intent.canceled',
    ];

    /**
     * The events about a dispute, each of which carries the dispute. An inquiry that becomes a chargeback stays the
     * same dispute and announces itself with `charge.dispute.funds_withdrawn`, and a won one with
     * `charge.dispute.funds_reinstated`, a late win included.
     */
    private const array DISPUTE_EVENTS = ['charge.dispute.created', 'charge.dispute.funds_withdrawn', 'charge.dispute.funds_reinstated', 'charge.dispute.closed'];

    /**
     * The events about a refund. A refund of a payment is reported only where it failed; a return of money from a
     * customer's balance to the customer's bank, which names no payment, at every state it reaches.
     */
    private const array REFUND_EVENTS = ['refund.failed', 'refund.updated', 'charge.refund.updated'];

    /** The event about a Checkout Session that ran out before the customer paid. */
    private const string SESSION_EXPIRED = 'checkout.session.expired';

    /** A movement of a customer's cash balance: money a bank transfer left there, or money on its way back to the bank. */
    private const string CASH_BALANCE_MOVED = 'customer_cash_balance_transaction.created';

    /**
     * @param  ?bool  $accountTestmode  whether the account runs in Stripe's test mode, as the application named it on its
     *                                  `PaymentAccount`; every change carries it, so a test-mode event on a live
     *                                  account's endpoint reaches only the effects that ask for one
     */
    public function __construct(
        private StripeClient $stripe,
        private string $account,
        private ?bool $accountTestmode = null,
    ) {}

    /**
     * Every event type this mapper reads, for the webhook endpoint of an account to subscribe to.
     *
     * @return list<string>
     */
    public static function events(): array
    {
        return [...self::INTENT_EVENTS, 'charge.refunded', ...self::DISPUTE_EVENTS, ...self::REFUND_EVENTS, self::SESSION_EXPIRED, self::CASH_BALANCE_MOVED];
    }

    /**
     * What a signed event reports, or, for a request that names a payment by its reference instead of carrying an
     * event, where that payment stands now, read back with the account's key: the `cs_` reference a charge on
     * Stripe's checkout page returned, or a payment intent. The webhook endpoint verifies the signature first, so a
     * reference reaches this only from the application's own code, through
     * {@see AccountWebhooks::read()}.
     *
     * An event or an answer it cannot read is refused with the id of the payment or of the object it can name, rather
     * than read as a payment with nothing to report. The receiver then answers no 200 and leaves the delivery
     * unhandled, so Stripe delivers it again.
     *
     * @return iterable<AccountPaymentChanged|AccountCustomerBalanceChanged|AccountCustomerBalanceRefundChanged>
     *
     * @throws AccountWebhookUnreadable where Stripe states an event, a payment, a dispute or a movement of a balance under a status the package does not know or in a way it cannot read
     */
    public function map(Request $request): iterable
    {
        $event = $this->eventIn($request);

        if ($event === null) {
            return $this->ofReference($request->input('id'));
        }

        [$type, $object, $testmode] = $event;
        $id = $object['id'] ?? null;

        if ($type === self::CASH_BALANCE_MOVED) {
            return [$this->ofCashBalanceMovement($object)];
        }

        if (in_array($type, self::REFUND_EVENTS, true) && $this->returnsABalance($object)) {
            return [$this->ofBalanceRefund($object, $testmode)];
        }

        $intent = $object['payment_intent'] ?? null;
        $change = match (true) {
            in_array($type, self::INTENT_EVENTS, true) => $this->ofIntentEvent($type, $id),
            $type === 'charge.refunded' => $this->ofNamedIntent($this->intentNamedBy($type, $id, $intent)),
            in_array($type, self::DISPUTE_EVENTS, true) => $this->ofNamedIntent($this->intentNamedBy($type, $id, $intent), dispute: $object),
            in_array($type, self::REFUND_EVENTS, true) && ($object['status'] ?? null) === 'failed' => $this->ofNamedIntent(
                $this->intentNamedBy($type, $id, $intent),
                AccountPaymentStatus::RefundFailed,
                refund: is_string($id) ? $id : null,
            ),
            $type === self::SESSION_EXPIRED => $this->ofExpiredSession($object),
            default => null,
        };

        return $change instanceof AccountPaymentChanged ? [$change] : [];
    }

    /**
     * The payment an event is about, read from the event alone, as the change this mapper reports for it names the
     * payment: the intent an event about the intent is, the intent a charge, a dispute or a refund names, and the
     * Checkout Session that expired. An event this mapper reports nothing for is named all the same where it names an
     * intent, such as a refund that went through. A movement of a customer's balance is named by the payment intent it
     * names, and otherwise by the customer; a return of a balance to the customer's bank by its refund. A request that
     * carries no event, such as a reference a return page reads back, is no delivery and names none.
     */
    public function paymentReference(Request $request): ?string
    {
        $event = $this->eventIn($request);

        if ($event === null) {
            return null;
        }

        [$type, $object] = $event;
        $reference = match (true) {
            in_array($type, self::INTENT_EVENTS, true), $type === self::SESSION_EXPIRED => $object['id'] ?? null,
            $type === self::CASH_BALANCE_MOVED => $this->intentOfMovement($object) ?? ($object['customer'] ?? null),
            in_array($type, self::REFUND_EVENTS, true) && $this->returnsABalance($object) => $object['id'] ?? null,
            default => $object['payment_intent'] ?? null,
        };

        return is_string($reference) && $reference !== '' ? $reference : null;
    }

    /**
     * The other id a delivery goes by: the payment intent an expired Checkout Session holds, which its payment goes by
     * from the customer's first attempt to pay on, and the customer a movement of a balance or a return of one belongs
     * to, so that the customer's id reaches every delivery about the customer's balance. Every other event names its
     * payment by one id, and a session nobody tried to pay holds no intent.
     */
    public function otherPaymentReference(Request $request): ?string
    {
        $event = $this->eventIn($request);

        if ($event === null) {
            return null;
        }

        [$type, $object] = $event;
        $other = match (true) {
            $type === self::SESSION_EXPIRED => $object['payment_intent'] ?? null,
            $type === self::CASH_BALANCE_MOVED,
            in_array($type, self::REFUND_EVENTS, true) && $this->returnsABalance($object) => $object['customer'] ?? null,
            default => null,
        };

        return is_string($other) && $other !== '' ? $other : null;
    }

    /**
     * The type of the event a request carries, the object it is about, and whether the event ran in test mode, or null
     * for a request that carries no event. The event says its mode itself, `livemode: false`, which matters for an
     * object that carries no mode of its own, such as a refund.
     *
     * @return array{0: string, 1: array<array-key, mixed>, 2: bool}|null
     */
    private function eventIn(Request $request): ?array
    {
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload)) {
            return null;
        }

        $type = $payload['type'] ?? null;
        $data = $payload['data'] ?? null;
        $object = is_array($data) ? ($data['object'] ?? null) : null;

        return is_string($type) && is_array($object) ? [$type, $object, ($payload['livemode'] ?? null) === false] : null;
    }

    /**
     * What an event about the intent itself reports: the intent it names, read back as a reference to it would be. A
     * `payment_intent.succeeded` delivered after a refund reports the refund, and so does a replay of it. An event
     * whose intent carries no id the package can read is refused, so the delivery stays unhandled and comes again.
     *
     * @param  mixed  $intentId  the intent the event's object names, untyped in the SDK's StripeObject
     */
    private function ofIntentEvent(string $type, mixed $intentId): ?AccountPaymentChanged
    {
        return is_string($intentId) && $intentId !== ''
            ? $this->ofIntentReference($intentId)
            : throw AccountWebhookUnreadable::unreadableField("Stripe reported {$type} for a payment intent without an id the package can read.", 'id');
    }

    /**
     * What an intent read back reports in a state in which nothing has gone back yet: on its way, authorized,
     * canceled or declined. The refunded and the charged-back amount are zero.
     *
     * @param  array<array-key, mixed>  $intent
     */
    private function ofIntent(array $intent, AccountPaymentStatus $status): AccountPaymentChanged
    {
        $id = $intent['id'] ?? null;

        if (! is_string($id) || $id === '') {
            throw AccountWebhookUnreadable::unreadableField('Stripe answered a payment intent without an id the package can read.', 'id');
        }

        $amount = $this->amountOfThePayment($id, $intent);

        return $this->change(
            $id,
            $status,
            $amount,
            Money::zero($amount->currency),
            Money::zero($amount->currency),
            $intent['metadata'] ?? null,
            testmode: ($intent['livemode'] ?? null) === false,
            method: StripeBankTransfer::methodOf($intent),
            instructions: StripeBankTransfer::instructions($intent),
            cardCountry: $this->cardCountryOf($intent),
            captureBefore: $status === AccountPaymentStatus::Authorized ? $this->captureBeforeOf($intent) : null,
        );
    }

    /**
     * Where the payment a reference names stands, as its webhook would report it, or nothing for a reference that is
     * neither a session nor an intent, or one Stripe does not know. An error that says nothing about the payment
     * travels.
     *
     * @param  mixed  $reference  a payment reference as the payload or the caller holds it
     * @return list<AccountPaymentChanged>
     */
    private function ofReference(mixed $reference): array
    {
        if (! is_string($reference)) {
            return [];
        }

        try {
            $change = match (true) {
                str_starts_with($reference, 'cs_') => $this->ofSessionReference($reference),
                str_starts_with($reference, 'pi_') => $this->ofIntentReference($reference),
                default => null,
            };
        } catch (RateLimitException $rateLimited) {
            // A 429 is a subclass of InvalidRequestException in the SDK, and says nothing about the payment.
            throw $rateLimited;
        } catch (InvalidRequestException $refusal) {
            if ($refusal->getHttpStatus() !== 404) {
                throw $refusal;
            }

            $change = null;
        }

        return $change instanceof AccountPaymentChanged ? [$change] : [];
    }

    /**
     * A Checkout Session read back: an expired one as `checkout.session.expired` reports it, a completed one through
     * its payment intent, as the intent's events report it, and an open one as nothing. The customer may still pay an
     * open session, with another method after a declined one, so it has no state to report yet. A completed session
     * without a payment intent the package can read, and a status it does not know, are refused with Stripe's word.
     */
    private function ofSessionReference(string $sessionId): ?AccountPaymentChanged
    {
        $session = $this->stripe->checkout->sessions->retrieve($sessionId)->toArray();
        $intent = $session['payment_intent'] ?? null;
        $status = $session['status'] ?? null;

        return match ($status) {
            'expired' => $this->ofExpiredSession($session),
            'complete' => is_string($intent) && $intent !== ''
                ? $this->ofIntentReference($intent)
                : throw AccountWebhookUnreadable::unreadableField("Stripe answered the completed Checkout Session {$sessionId} without a payment intent the package can read.", 'payment_intent'),
            'open' => null,
            default => throw $this->unknownStatus("Stripe answered the Checkout Session {$sessionId}", $status),
        };
    }

    /**
     * A payment intent read back, in the status its own state names, as the intent's events report it. One that still
     * waits for a method, a confirmation or an authentication reports nothing; one whose last attempt was declined
     * reports `Failed`, as `payment_intent.payment_failed` does. A bank transfer waiting for its money reports
     * `Pending`, with the account and the reference to pay with. A status the package does not know is refused with
     * Stripe's word, so the delivery stays unhandled rather than reporting nothing about a payment that moved.
     */
    private function ofIntentReference(string $intentId): ?AccountPaymentChanged
    {
        $intent = $this->stripe->paymentIntents->retrieve($intentId, ['expand' => ['latest_charge']])->toArray();
        $status = $intent['status'] ?? null;

        return match ($status) {
            'succeeded' => $this->standingOf($intentId, $intent),
            'processing' => $this->ofIntent($intent, AccountPaymentStatus::Pending),
            'requires_capture' => $this->ofIntent($intent, AccountPaymentStatus::Authorized),
            'canceled' => $this->ofIntent($intent, AccountPaymentStatus::Canceled),
            'requires_payment_method' => is_array($intent['last_payment_error'] ?? null) ? $this->ofIntent($intent, AccountPaymentStatus::Failed) : null,
            'requires_action' => StripeBankTransfer::instructions($intent) instanceof PaymentInstructions ? $this->ofIntent($intent, AccountPaymentStatus::Pending) : null,
            'requires_confirmation' => null,
            default => throw $this->unknownStatus("Stripe answered payment intent {$intentId}", $status),
        };
    }

    /**
     * What an expired Checkout Session reports: its amount, nothing gone back, and the metadata its charge set. A
     * session in another mode than `payment` takes no payment and reports nothing.
     *
     * @param  array<array-key, mixed>  $session
     */
    private function ofExpiredSession(array $session): ?AccountPaymentChanged
    {
        $id = $session['id'] ?? null;
        $total = $session['amount_total'] ?? null;
        $currency = $session['currency'] ?? null;

        if (($session['mode'] ?? null) !== 'payment') {
            return null;
        }

        if (! is_string($id) || $id === '' || ! is_int($total) || ! is_string($currency) || $currency === '') {
            $named = is_string($id) && $id !== '' ? $id : 'without an id';

            throw AccountWebhookUnreadable::unreadableField(
                "Stripe reported the expired Checkout Session {$named} without an amount and a currency the package can read.",
                match (true) {
                    ! is_string($id) || $id === '' => 'id',
                    ! is_int($total) => 'amount_total',
                    default => 'currency',
                },
            );
        }

        $amount = StripeAmount::toMoney($total, $currency);

        return $this->change($id, AccountPaymentStatus::Expired, $amount, Money::zero($amount->currency), Money::zero($amount->currency), $session['metadata'] ?? null, testmode: ($session['livemode'] ?? null) === false);
    }

    /**
     * What an event about a refund or a dispute reports, from the intent it names, read back with its latest charge and
     * its chargebacks.
     *
     * A chargeback the bank holds, open or lost, outranks the rest, because the bank holds the money whatever happened
     * to the refunds. Without one, a failed refund says so, and otherwise the refunded amount decides between a payment
     * that stands paid, a partial and a full refund.
     *
     * @param  array<array-key, mixed>|null  $dispute  the dispute the event carries, as it stands now
     * @param  string  $intentId  the intent a refund or a dispute names, read by {@see self::intentNamedBy()}
     */
    private function ofNamedIntent(string $intentId, ?AccountPaymentStatus $status = null, ?string $refund = null, ?array $dispute = null): AccountPaymentChanged
    {
        return $this->standingOf($intentId, $this->stripe->paymentIntents->retrieve($intentId, ['expand' => ['latest_charge']])->toArray(), $status, $refund, $dispute);
    }

    /**
     * The payment intent an event about a refund or a dispute names. An event that names none the package can read
     * is refused with the id of its object, so the delivery stays unhandled and comes again, rather than reporting
     * nothing about money that went back.
     *
     * @param  mixed  $objectId  the id of the event's object, untyped in the SDK's StripeObject
     * @param  mixed  $intent  the intent the object names, untyped in the SDK's StripeObject
     */
    private function intentNamedBy(string $type, mixed $objectId, mixed $intent): string
    {
        if (is_string($intent) && $intent !== '') {
            return $intent;
        }

        $object = is_string($objectId) && $objectId !== '' ? $objectId : 'an object without an id';

        throw AccountWebhookUnreadable::unreadableField("Stripe reported {$type} for {$object} without a payment intent the package can read.", 'payment_intent');
    }

    /**
     * Where a paid intent stands, from the intent read back with its latest charge.
     *
     * An intent without an amount, or without a latest charge and an amount refunded the package can read, is refused,
     * rather than read as a payment with nothing gone back. A chargeback that stands with an amount the sum cannot
     * take, unreadable or in another currency, makes the payment charged back all the same: the bank holds money.
     *
     * @param  array<array-key, mixed>  $intent
     * @param  array<array-key, mixed>|null  $dispute
     */
    private function standingOf(string $intentId, array $intent, ?AccountPaymentStatus $status = null, ?string $refund = null, ?array $dispute = null): AccountPaymentChanged
    {
        $amount = $this->amountOfThePayment($intentId, $intent);
        $charge = $intent['latest_charge'] ?? null;
        $refundedMinor = is_array($charge) ? ($charge['amount_refunded'] ?? null) : null;

        if (! is_int($refundedMinor)) {
            throw AccountWebhookUnreadable::unreadableField("Stripe answered payment intent {$intentId} without a latest charge and an amount refunded the package can read.", 'latest_charge.amount_refunded');
        }

        $refunded = StripeAmount::toMoney($refundedMinor, $amount->currency);
        $chargebacks = $this->chargebacksOf($intentId, $dispute);
        $held = Money::zero($amount->currency);
        $uncounted = false;

        foreach ($chargebacks as $chargeback) {
            if ($chargeback->outcome === ChargebackOutcome::Reversed) {
                continue;
            }

            if ($chargeback->amount instanceof Money && $chargeback->amount->currency === $amount->currency) {
                $held = $held->plus($chargeback->amount);
            } else {
                $uncounted = true;
            }
        }

        return $this->change(
            $intentId,
            match (true) {
                $held->isPositive() || $uncounted => AccountPaymentStatus::ChargedBack,
                $status instanceof AccountPaymentStatus => $status,
                ! $refunded->isPositive() => AccountPaymentStatus::Paid,
                $refunded->lessThan($amount) => AccountPaymentStatus::PartiallyRefunded,
                default => AccountPaymentStatus::Refunded,
            },
            $amount,
            $refunded,
            $held,
            $intent['metadata'] ?? null,
            $refund,
            ($intent['livemode'] ?? null) === false,
            $chargebacks,
            StripeBankTransfer::methodOf($intent),
            cardCountry: $this->cardCountryOf($intent),
        );
    }

    /**
     * Until when Stripe holds the reservation of the card the intent's latest charge ran with, as
     * `payment_method_details.card.capture_before` states it in Unix seconds, or null for a charge with another
     * method, one that is not expanded and one that names no deadline.
     *
     * @param  array<array-key, mixed>  $intent
     */
    private function captureBeforeOf(array $intent): ?CarbonImmutable
    {
        $charge = $intent['latest_charge'] ?? null;
        $details = is_array($charge) ? ($charge['payment_method_details'] ?? null) : null;
        $card = is_array($details) && ($details['type'] ?? null) === 'card' ? ($details['card'] ?? null) : null;
        $until = is_array($card) ? ($card['capture_before'] ?? null) : null;

        return is_int($until) ? CarbonImmutable::createFromTimestampUTC($until) : null;
    }

    /**
     * The country that issued the card the intent's latest charge ran with, as Stripe names it under
     * `payment_method_details.card`, or null for a charge with another method, one that is not expanded and one that
     * names no country of two letters.
     *
     * @param  array<array-key, mixed>  $intent
     */
    private function cardCountryOf(array $intent): ?string
    {
        $charge = $intent['latest_charge'] ?? null;
        $details = is_array($charge) ? ($charge['payment_method_details'] ?? null) : null;

        if (! is_array($details) || ($details['type'] ?? null) !== 'card') {
            return null;
        }

        $card = $details['card'] ?? null;
        $country = is_array($card) ? ($card['country'] ?? null) : null;

        return is_string($country) && preg_match('/^[A-Za-z]{2}\z/', $country) === 1 ? strtoupper($country) : null;
    }

    /**
     * The chargebacks of the payment intent: those Stripe lists, with the dispute the event carries in place of its
     * listed copy, because the event is the newer of the two. Where the key may not read disputes, the event's own
     * dispute is the list.
     *
     * @param  array<array-key, mixed>|null  $dispute
     * @return list<PaymentChargeback>
     */
    private function chargebacksOf(string $intentId, ?array $dispute): array
    {
        $own = $dispute !== null ? $this->chargebackOf($dispute) : null;
        $ownId = $dispute !== null && is_string($dispute['id'] ?? null) ? $dispute['id'] : null;
        $chargebacks = [];
        $placed = false;

        foreach ($this->listedChargebacks($intentId) as $listed) {
            if ($ownId === null || $listed->reference !== $ownId) {
                $chargebacks[] = $listed;

                continue;
            }

            // The event's copy decides, and an inquiry it carries has no place in the list at all.
            if ($own instanceof PaymentChargeback) {
                $chargebacks[] = $own;
            }

            $placed = true;
        }

        if (! $placed && $own instanceof PaymentChargeback) {
            $chargebacks[] = $own;
        }

        return $chargebacks;
    }

    /**
     * Every chargeback Stripe lists for the payment intent, read on each event that reads the intent back. An event
     * about the intent itself is not one of them: it carries the intent, and a dispute needs a charge that succeeded
     * before it.
     *
     * @return list<PaymentChargeback>
     */
    private function listedChargebacks(string $intentId): array
    {
        try {
            $listed = $this->stripe->disputes->all(['payment_intent' => $intentId, 'limit' => 100]);
        } catch (PermissionException $exception) {
            // A restricted key the merchant gave no right to read disputes keeps failing this read, and a delivery
            // that failed on it would fail for good. The change goes out with the dispute its event carries at most,
            // and the warning names the account, so the right can be added (`disputes_read`, which missingRights()
            // asks for).
            Log::warning('billing: a Stripe account may not read disputes, so its payment change counts only the dispute its event carries', [
                'account' => $this->account,
                'payment' => $intentId,
                'error' => $exception->getMessage(),
            ]);

            return [];
        }

        $chargebacks = [];

        foreach ($listed as $dispute) {
            $chargeback = $this->chargebackOf($dispute->toArray());

            if ($chargeback instanceof PaymentChargeback) {
                $chargebacks[] = $chargeback;
            }
        }

        return $chargebacks;
    }

    /**
     * One dispute as a chargeback, with its time, reason and outcome, or null where it is none.
     *
     * A dispute that was won gave the money back, and a lost one leaves it with the bank. An inquiry (`warning_*`) and
     * a prevented dispute never became a chargeback, and Stripe takes no money for either. Stripe names a reason by its
     * code alone, such as `fraudulent`. The fee is read as the platform's mapper reads it, see {@see StripeDisputeFee}.
     *
     * @param  array<array-key, mixed>  $values
     */
    private function chargebackOf(array $values): ?PaymentChargeback
    {
        $id = $values['id'] ?? null;
        $status = $values['status'] ?? null;

        if (is_string($status) && (str_starts_with($status, 'warning_') || $status === 'prevented')) {
            return null;
        }

        if (! is_string($id) || $id === '') {
            throw AccountWebhookUnreadable::unreadableField('Stripe reported a dispute without an id the package can read.', 'id');
        }

        // An amount the package cannot read leaves the chargeback without one rather than out of the list, and a status
        // it cannot read keeps it open: the bank took the money back all the same.
        $amount = $this->moneyOf($values);
        $created = $values['created'] ?? null;
        $reason = $values['reason'] ?? null;

        return new PaymentChargeback(
            $id,
            $amount,
            match ($status) {
                'won' => ChargebackOutcome::Reversed,
                'lost' => ChargebackOutcome::Lost,
                default => ChargebackOutcome::Open,
            },
            is_int($created) ? CarbonImmutable::createFromTimestampUTC($created) : null,
            is_string($reason) && $reason !== '' ? $reason : null,
            fee: $amount instanceof Money ? StripeDisputeFee::from($values, $amount->currency) : null,
        );
    }

    /**
     * The change, with the payment's own mode: Stripe marks every object of a test-mode request `livemode: false`.
     *
     * @param  list<PaymentChargeback>  $chargebacks
     * @param  mixed  $metadata  the payment's metadata, untyped in the SDK's StripeObject
     */
    private function change(string $paymentReference, AccountPaymentStatus $status, Money $amount, Money $refunded, Money $chargedBack, mixed $metadata, ?string $refund = null, bool $testmode = false, array $chargebacks = [], ?string $method = null, ?PaymentInstructions $instructions = null, ?string $cardCountry = null, ?CarbonImmutable $captureBefore = null): AccountPaymentChanged
    {
        $values = is_array($metadata) ? $metadata : [];
        $kept = [];

        foreach ($values as $key => $value) {
            if (is_string($key) && $key !== ChargeOptions::RESERVED_METADATA_KEY && (is_string($value) || is_int($value))) {
                $kept[$key] = $value;
            }
        }

        $reference = $values[ChargeOptions::RESERVED_METADATA_KEY] ?? null;

        return new AccountPaymentChanged(
            'stripe',
            $this->account,
            $paymentReference,
            $status,
            $amount,
            $refunded,
            $chargedBack,
            is_string($reference) && $reference !== '' ? $reference : null,
            $kept,
            $refund,
            $testmode,
            $chargebacks,
            CarbonImmutable::now(),
            $method,
            $instructions,
            $cardCountry,
            $captureBefore,
            $this->accountTestmode,
        );
    }

    /**
     * A movement of a customer's cash balance, with the payment or the refund it names: Stripe names the payment intent
     * of `applied_to_payment` and `unapplied_from_payment`, and the refund of `refunded_from_payment`, under the key of
     * the type. A movement without an id, type, customer, currency, amounts or moment the package can read is refused,
     * so the delivery stays unhandled and comes again, rather than reporting nothing about money that moved.
     *
     * @param  array<array-key, mixed>  $movement
     */
    private function ofCashBalanceMovement(array $movement): AccountCustomerBalanceChanged
    {
        $id = $movement['id'] ?? null;
        $type = $movement['type'] ?? null;
        $customer = $movement['customer'] ?? null;
        $currency = $movement['currency'] ?? null;
        $net = $movement['net_amount'] ?? null;
        $ending = $movement['ending_balance'] ?? null;
        $created = $movement['created'] ?? null;

        if (! is_string($id) || $id === '') {
            throw AccountWebhookUnreadable::unreadableField('Stripe reported a customer balance transaction without an id the package can read.', 'id');
        }

        if (! is_string($type) || $type === '' || ! is_string($customer) || $customer === '' || ! is_string($currency) || $currency === ''
            || ! is_int($net) || ! is_int($ending) || ! is_int($created)) {
            throw AccountWebhookUnreadable::unreadableField(
                "Stripe reported the customer balance transaction {$id} without a type, a customer, a currency, its amounts and a moment the package can read.",
                match (true) {
                    ! is_string($type) || $type === '' => 'type',
                    ! is_string($customer) || $customer === '' => 'customer',
                    ! is_string($currency) || $currency === '' => 'currency',
                    ! is_int($net) => 'net_amount',
                    ! is_int($ending) => 'ending_balance',
                    default => 'created',
                },
            );
        }

        $details = $movement[$type] ?? null;
        $refund = is_array($details) ? ($details['refund'] ?? null) : null;

        return new AccountCustomerBalanceChanged(
            provider: 'stripe',
            account: $this->account,
            customer: $customer,
            transaction: $id,
            type: $type,
            netAmount: StripeAmount::toMoney($net, $currency),
            endingBalance: StripeAmount::toMoney($ending, $currency),
            paymentReference: $this->intentOfMovement($movement),
            refundReference: is_string($refund) && $refund !== '' ? $refund : null,
            testmode: ($movement['livemode'] ?? null) === false,
            occurredAt: CarbonImmutable::createFromTimestamp($created),
        );
    }

    /**
     * The payment intent a movement of a customer's balance names under the key of its type, as `applied_to_payment`
     * and `unapplied_from_payment` do, or null for a movement that names none.
     *
     * @param  array<array-key, mixed>  $movement
     */
    private function intentOfMovement(array $movement): ?string
    {
        $type = $movement['type'] ?? null;
        $details = is_string($type) ? ($movement[$type] ?? null) : null;
        $intent = is_array($details) ? ($details['payment_intent'] ?? null) : null;

        return is_string($intent) && $intent !== '' ? $intent : null;
    }

    /**
     * Whether a refund returns money from a customer's balance to the customer's bank. Such a refund names its customer
     * and neither a payment intent nor a charge, and every refund of a payment names both.
     *
     * @param  array<array-key, mixed>  $refund
     */
    private function returnsABalance(array $refund): bool
    {
        $customer = $refund['customer'] ?? null;

        return ($refund['payment_intent'] ?? null) === null
            && ($refund['charge'] ?? null) === null
            && is_string($customer) && $customer !== '';
    }

    /**
     * Where a return of money from a customer's balance to the customer's bank stands, read from the refund the event
     * carries. A refund without an id, status, amount or currency the package can read is refused, so the delivery
     * stays unhandled and comes again, rather than reporting nothing about money on its way back.
     *
     * @param  array<array-key, mixed>  $refund
     * @param  bool  $testmode  whether the event ran in test mode, since a refund carries no mode of its own
     */
    private function ofBalanceRefund(array $refund, bool $testmode): AccountCustomerBalanceRefundChanged
    {
        $id = $refund['id'] ?? null;
        $status = $refund['status'] ?? null;
        $amount = $refund['amount'] ?? null;
        $currency = $refund['currency'] ?? null;
        $customer = $refund['customer'] ?? null;
        $reason = $refund['failure_reason'] ?? null;
        $metadata = $refund['metadata'] ?? null;

        if (! is_string($id) || $id === '') {
            throw AccountWebhookUnreadable::unreadableField('Stripe reported a return from a customer balance without an id the package can read.', 'id');
        }

        // returnsABalance() has read the customer before this is reached, so the check of it only narrows its type,
        // and the field a refusal names is one of the other three.
        if (! is_string($status) || $status === '' || ! is_int($amount) || ! is_string($currency) || $currency === '' || ! is_string($customer)) {
            throw AccountWebhookUnreadable::unreadableField(
                "Stripe reported the return {$id} from a customer balance without a status, an amount and a currency the package can read.",
                match (true) {
                    ! is_string($status) || $status === '' => 'status',
                    ! is_int($amount) => 'amount',
                    default => 'currency',
                },
            );
        }

        $kept = [];

        foreach (is_array($metadata) ? $metadata : [] as $key => $value) {
            if (is_string($key) && (is_string($value) || is_int($value))) {
                $kept[$key] = $value;
            }
        }

        return new AccountCustomerBalanceRefundChanged(
            provider: 'stripe',
            account: $this->account,
            customer: $customer,
            refund: $id,
            status: $status,
            amount: StripeAmount::toMoney($amount, $currency),
            failureReason: is_string($reason) && $reason !== '' ? $reason : null,
            metadata: $kept,
            testmode: $testmode,
        );
    }

    /**
     * The amount of a Stripe object that states one, or null where it states none.
     *
     * @param  array<array-key, mixed>  $object
     */
    private function moneyOf(array $object): ?Money
    {
        $amount = $object['amount'] ?? null;
        $currency = $object['currency'] ?? null;

        return is_int($amount) && is_string($currency) && $currency !== '' ? StripeAmount::toMoney($amount, $currency) : null;
    }

    /**
     * The amount of a payment intent the change reports. An intent without an amount and a currency the package can
     * read is refused with its id, so the delivery stays unhandled and comes again, rather than reporting nothing
     * about a payment that moved.
     *
     * @param  array<array-key, mixed>  $intent
     */
    private function amountOfThePayment(string $intentId, array $intent): Money
    {
        return $this->moneyOf($intent)
            ?? throw AccountWebhookUnreadable::unreadableField("Stripe answered payment intent {$intentId} without an amount and a currency the package can read.", is_int($intent['amount'] ?? null) ? 'currency' : 'amount');
    }

    /**
     * The refusal of a payment under a status the package does not know, with Stripe's word for it, or of one without a
     * status the package can read.
     *
     * @param  string  $named  the start of the message, which names the payment
     * @param  mixed  $status  the field as the event's object hands it over, read for the message before its type is known
     */
    private function unknownStatus(string $named, mixed $status): AccountWebhookUnreadable
    {
        return is_string($status) && $status !== ''
            ? AccountWebhookUnreadable::unknownStatus("{$named} with the status `{$status}`, which the package does not know.", $status)
            : AccountWebhookUnreadable::unreadableField("{$named} without a status the package can read.", 'status');
    }
}
