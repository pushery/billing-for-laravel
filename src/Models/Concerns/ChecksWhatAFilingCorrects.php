<?php

declare(strict_types=1);

namespace Pushery\Billing\Models\Concerns;

use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Stamps the moment of a filing, and refuses one whose sequence and reference to a corrected filing disagree.
 *
 * @internal
 */
trait ChecksWhatAFilingCorrects
{
    /** Not `booted()`, because a subclass replaces that method when it writes its own. */
    protected static function bootChecksWhatAFilingCorrects(): void
    {
        self::creating(static function (self $filing): void {
            $filing->filed_at ??= Carbon::now();

            // The sequence and the reference state the same thing, and a row where they disagree is the one
            // shape this table exists to forbid. A correction that names nothing is a second first report,
            // whatever the sequence number on it says; a first filing that names a predecessor claims to
            // correct something while occupying the slot of the original.
            $names = $filing->corrects_filing_id !== null;

            if ($filing->isFirstFiling() && $names) {
                throw new RuntimeException(
                    'A first filing corrects nothing, so it cannot name a filing it corrects. File it as a '
                    .'correction — sequence 1 or higher — if that is what it is.'
                );
            }

            if (! $filing->isFirstFiling() && ! $names) {
                throw new RuntimeException(
                    'A correction must name the filing it corrects. A correction run without a reference to '
                    .'what it corrects is a second first report, and reporting a period twice is the '
                    .'direction that gets sanctioned.'
                );
            }
        });
    }
}
