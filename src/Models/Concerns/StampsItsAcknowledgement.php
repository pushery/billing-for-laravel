<?php

declare(strict_types=1);

namespace Pushery\Billing\Models\Concerns;

use Carbon\CarbonImmutable;

/**
 * Stamps the moment an acknowledgement is written.
 *
 * @internal
 */
trait StampsItsAcknowledgement
{
    /** Not `booted()`, because a subclass replaces that method when it writes its own. */
    protected static function bootStampsItsAcknowledgement(): void
    {
        self::creating(static function (self $acknowledgement): void {
            $acknowledgement->acknowledged_at ??= CarbonImmutable::now();
        });
    }
}
