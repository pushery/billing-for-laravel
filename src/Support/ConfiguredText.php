<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Illuminate\Support\Facades\Lang;

/**
 * A configured text: a translation key, a JSON string included, read in the current locale, or the text as written.
 *
 * @internal
 */
final class ConfiguredText
{
    /**
     * The text an entry stands for, trimmed, or null where it names none.
     *
     * @param  mixed  $entry  a value of the package's config, which a host may have set to any type
     */
    public static function from(mixed $entry): ?string
    {
        if (! is_string($entry) || trim($entry) === '') {
            return null;
        }

        $text = Lang::has($entry) ? Lang::get($entry) : $entry;

        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }
}
