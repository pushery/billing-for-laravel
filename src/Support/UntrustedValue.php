<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

/**
 * A value nobody checked, made fit to quote in a message.
 *
 * The tax failures quote the value they refuse, because that is what tells an operator which one failed. Their
 * messages do not stay in memory: the package writes them into failure-reason columns and logs. So the value loses
 * its control characters, which would forge line structure in a log, and it is cut after 32 characters, with an
 * ellipsis where it was cut. A value with nothing printable left is named instead of quoted, because an empty pair
 * of quotes reads as a missing value rather than one that cannot be shown.
 *
 * Internal: no file this package publishes calls it. A published file runs in the host's own namespace, and the
 * first one to call this class would make it public API.
 *
 * @internal
 */
final class UntrustedValue
{
    /**
     * The value as a message shows it: `(empty)` for the empty string, `(blank)` for a value without a printable
     * character, such as spaces, line breaks or bytes that are not UTF-8, and otherwise the value without its
     * control characters, cut after 32 characters.
     */
    public static function readable(string $value): string
    {
        // A value that is not UTF-8 fails the replacement, so none of its bytes are shown.
        $clean = preg_replace('/[^\P{C}]++/u', '', $value) ?? '';

        if (trim($clean) === '') {
            return $value === '' ? '(empty)' : '(blank)';
        }

        return mb_strlen($clean) > 32 ? mb_substr($clean, 0, 32).'…' : $clean;
    }
}
