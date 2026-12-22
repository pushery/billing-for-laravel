<?php

declare(strict_types=1);

namespace Pushery\Billing\Enums;

/**
 * Why the package could not read what a provider stated about a payment, a dispute or a movement of a customer's
 * balance of a payment account.
 */
enum UnreadableReason: string
{
    /** The provider names a status the package does not know, such as one the provider added later. */
    case UnknownStatus = 'unknown_status';

    /** A field the package reads is missing or in another form, such as an amount stated as text. */
    case UnreadableField = 'unreadable_field';
}
