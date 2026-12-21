<?php

declare(strict_types=1);

namespace Pushery\Billing\Exceptions;

use Pushery\Billing\Enums\OrderStatus;
use RuntimeException;

/**
 * Thrown when a payment page is asked for a charge on the mandate that cannot be paid on one: the owner has no charge
 * under the reference, or the charge is not open. `$status` is the charge's status, or null where there is no such
 * charge, so a caller can tell the owner that the charge is paid already, or that a payment for it is in progress.
 *
 * @pest-mutate-ignore: ConcatSwitchSides,ConcatRemoveLeft,ConcatRemoveRight
 */
final class ChargeNotPayableOnAPage extends RuntimeException
{
    private function __construct(string $message, public readonly ?OrderStatus $status)
    {
        parent::__construct($message);
    }

    public static function unknown(string $reference): self
    {
        return new self(sprintf('The owner has no charge on the mandate under the reference "%s".', $reference), null);
    }

    public static function notOpen(string $reference, OrderStatus $status): self
    {
        return new self(sprintf('Only an open charge can be paid on a page, and the charge under the reference "%s" is %s.', $reference, $status->value), $status);
    }
}
