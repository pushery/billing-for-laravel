<?php

declare(strict_types=1);

namespace Pushery\Billing\Enums;

/**
 * Where one capture stands, as the provider reports it, in words that mean the same for every provider.
 */
enum CaptureStatus: string
{
    /** The provider accepted the capture and the money has not moved yet. It can still fail. */
    case Pending = 'pending';

    /** The money moved from the customer's hold to the merchant. */
    case Succeeded = 'succeeded';

    /** The capture failed after the provider accepted it, and the money stayed on hold or with the customer. */
    case Failed = 'failed';

    /**
     * The provider named a status this package does not know. Its own word is in the
     * `providerStatus` of the capture's state. The capture may still move the money, so it counts
     * as standing and is not one to make a second time, and whether the money moved needs a reader.
     */
    case Unknown = 'unknown';
}
