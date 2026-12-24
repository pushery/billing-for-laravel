<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Stripe;

/**
 * The languages of a customer in the form Stripe takes them, the `preferred_locales` of the customer.
 *
 * Stripe writes its mails to a customer in them, a receipt for one, in the order of the preference, and to a customer
 * without any in the default language the account has set. It takes IETF language tags there and refuses the whole
 * customer over any other value. Laravel's `de_AT` is one of those, so it goes as `de-AT`, and a locale that has no
 * such form is left out.
 *
 * @internal
 */
final class StripeCustomerLocales
{
    /**
     * The language tags of the locales that have one, in their order, and null where none has.
     *
     * @param  array<array-key, mixed>  $locales
     * @return non-empty-list<string>|null
     */
    public static function of(array $locales): ?array
    {
        $tags = [];

        foreach ($locales as $locale) {
            $tag = is_string($locale) ? str_replace('_', '-', $locale) : '';

            // A language, a script where the locale names one, and a region as letters or as a number.
            if (preg_match('/^[a-z]{2,3}(?:-[a-z]{4})?(?:-(?:[a-z]{2}|\d{3}))?$/iD', $tag) === 1) {
                $tags[] = $tag;
            }
        }

        return $tags === [] ? null : $tags;
    }
}
