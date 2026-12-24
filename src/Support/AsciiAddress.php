<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use InvalidArgumentException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Encoder\IdnAddressEncoder;
use Symfony\Component\Mime\Exception\ExceptionInterface;

/**
 * An email address with its domain in ASCII, which names the same inbox.
 *
 * A domain with an umlaut has such a form, `xn--bcher-kva.de` for `bücher.de`, and a mailer writes it by itself. Which of
 * the two an application gets depends on the browser the person uses. So the package keeps and shows an address the way
 * it came, and turns to the ASCII form where a check or a payment provider takes no other and where it compares two
 * addresses.
 *
 * The part in front of the `@` stays as it is. It has no such form, so an address with an umlaut there reaches its inbox
 * only where every mail server on the way takes Unicode addresses.
 *
 * @internal
 */
final readonly class AsciiAddress
{
    /** The address with its domain in ASCII, or the address as it came where its domain has no such form. */
    public static function of(string $address): string
    {
        try {
            $written = new IdnAddressEncoder()->encodeString($address);
        } catch (ExceptionInterface) {
            return $address;
        }

        // symfony/mime 7.4 writes a domain without an ASCII form as nothing, where a later one throws.
        return str_ends_with($written, '@') ? $address : $written;
    }

    /**
     * Whether the address is one a mail can go to, its domain in either form.
     *
     * The ASCII form leaves out characters no page shows, such as a soft hyphen that was pasted along, and the mailer
     * refuses an address that holds one. So the address has to pass the mailer's own check as well, the way it came.
     */
    public static function isValid(string $address): bool
    {
        if (filter_var(self::of($address), FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        try {
            new Address($address);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * The address in every form it can be kept in: as it came, with its domain in ASCII, and with its domain in letters.
     *
     * @return non-empty-list<string>
     */
    public static function spellings(string $address): array
    {
        $written = self::of($address);
        $inLetters = preg_replace_callback('/(?<=@)[^@]*xn--[^@]*$/iD', static function (array $domain): string {
            $letters = idn_to_utf8($domain[0]);

            return $letters === false ? $domain[0] : $letters;
        }, $written) ?? $written;

        return array_values(array_unique([$address, $written, $inLetters]));
    }
}
