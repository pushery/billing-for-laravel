<?php

declare(strict_types=1);

namespace Pushery\Billing\Exceptions;

use Pushery\Billing\Enums\UnreadableReason;
use UnexpectedValueException;

/**
 * A provider stated a payment, a dispute or a movement of a customer's balance of a payment account in a way the
 * package cannot read: the status is one it does not know, or a field it reads is missing or has another form.
 *
 * The mapper of the account's webhooks throws it. The receiver then dispatches `AccountDeliveryUnreadable`, answers
 * with an error and leaves the delivery unhandled, so the provider delivers it again. `AccountWebhooks::read()` throws
 * it as well. It is an `UnexpectedValueException`, so a caller that catches that class catches it too.
 *
 * @pest-mutate-ignore: ConcatSwitchSides,ConcatRemoveLeft,ConcatRemoveRight
 */
final class AccountWebhookUnreadable extends UnexpectedValueException
{
    /**
     * @param  UnreadableReason  $reason  whether the status is unknown or a field cannot be read
     * @param  ?string  $status  the provider's word for a status the package does not know, null for a field
     * @param  ?string  $field  the field the package cannot read, as the provider names it, null for a status
     */
    private function __construct(
        string $message,
        public readonly UnreadableReason $reason,
        public readonly ?string $status,
        public readonly ?string $field,
    ) {
        parent::__construct($message);
    }

    /** A status the package does not know, with the provider's word for it. */
    public static function unknownStatus(string $message, string $status): self
    {
        return new self($message, UnreadableReason::UnknownStatus, $status, null);
    }

    /** A field the package reads that is missing or in another form, as the provider names it. */
    public static function unreadableField(string $message, string $field): self
    {
        return new self($message, UnreadableReason::UnreadableField, null, $field);
    }
}
