<?php

declare(strict_types=1);

namespace Pushery\Billing\Exceptions;

use Pushery\Billing\Events\SecondPaymentRefundFailed;
use RuntimeException;

/**
 * The provider refused to refund a payment that had paid a period a second time.
 *
 * The queue asks again. Once it has given up, {@see SecondPaymentRefundFailed} names the payment and carries the reason.
 *
 * @pest-mutate-ignore: ConcatSwitchSides,ConcatRemoveLeft,ConcatRemoveRight
 */
final class SecondPaymentRefundRefused extends RuntimeException
{
    public function __construct(
        string $paymentReference,
        /** The provider's own words for the refusal, its error code where it gave no words, or null where it gave neither. */
        public readonly ?string $reason = null,
    ) {
        parent::__construct($reason === null
            ? "The provider refused to refund {$paymentReference}, which paid a period a second time."
            : "The provider refused to refund {$paymentReference}, which paid a period a second time: {$reason}");
    }
}
