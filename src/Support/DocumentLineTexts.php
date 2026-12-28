<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Illuminate\Support\Facades\Lang;
use Pushery\Billing\Enums\InvoiceCorrectionKind;

/**
 * The text of the line the package words itself on a document it issues beside the invoice of a billing cycle: a
 * document that belongs to an invoice, and the settlements, commission invoices and receipts of a marketplace.
 *
 * Every text is in the language it is asked for, which is that of the document: the invoice's for one that belongs to
 * it, the recipient's otherwise. The line freezes into the document, so it cannot be put right afterwards.
 *
 * @internal
 */
final class DocumentLineTexts
{
    /** The line of a settlement of what a seller sold through the platform. */
    public static function forSettlement(string $locale): string
    {
        return self::text('billing::invoice.platform_settlement', [], $locale);
    }

    /** The line of a buyer's receipt for a stretch of a subscription. */
    public static function forSubscriptionPeriod(string $locale): string
    {
        return self::text('billing::invoice.subscription_period', [], $locale);
    }

    /** The line of what a buyer bought, on their receipt or beside the platform's fee. */
    public static function forPurchase(string $locale): string
    {
        return self::text('billing::invoice.purchase', [], $locale);
    }

    /** The line of the platform's commission invoice to a seller. */
    public static function forCommission(string $locale): string
    {
        return self::text('billing::invoice.commission', [], $locale);
    }

    /** The line of the fee a buyer pays the platform, under the name the checkout shows it by. */
    public static function forServiceFee(string $locale): string
    {
        return self::text('billing::checkout.buyer_fee', [], $locale);
    }

    /** The line of a credit note for money that was refunded. */
    public static function forRefund(?string $number, string $locale): string
    {
        return self::naming('billing::invoice.refund', 'billing::invoice.refund_without_number', $number, [], $locale);
    }

    /** The line of a correction that reduces what was paid without money going back. */
    public static function forReductionOfConsideration(?string $number, string $locale): string
    {
        return self::naming(
            'billing::invoice.consideration_reduced',
            'billing::invoice.consideration_reduced_without_number',
            $number,
            [],
            $locale,
        );
    }

    /**
     * The one line of an invoice that charges part of another again, named by what that invoice supplied.
     *
     * @param  list<string>  $supplies  the lines of the other invoice
     */
    public static function forPartChargedAgain(array $supplies, ?string $number, string $locale): string
    {
        $supply = $supplies === [] ? self::text('billing::invoice.supply', [], $locale) : implode('; ', $supplies);

        return self::naming(
            'billing::invoice.part_charged_again',
            'billing::invoice.part_charged_again_without_number',
            $number,
            ['supply' => $supply],
            $locale,
        );
    }

    /** The line of a document that takes a settlement back, in full or in part. */
    public static function forSettlementCorrection(InvoiceCorrectionKind $kind, string $locale): string
    {
        return self::text(
            $kind === InvoiceCorrectionKind::Cancellation ? 'billing::invoice.cancellation_line' : 'billing::invoice.correction_line',
            [],
            $locale,
        );
    }

    /**
     * A text that names the invoice by its number, or the one worded without a number where the invoice has none. Both
     * keys are spelled out by the caller, so a search for a key finds where it is used.
     *
     * @param  array<string, string>  $replace
     */
    private static function naming(string $key, string $keyWithoutNumber, ?string $number, array $replace, string $locale): string
    {
        return $number === null
            ? self::text($keyWithoutNumber, $replace, $locale)
            : self::text($key, [...$replace, 'number' => $number], $locale);
    }

    /** @param  array<string, string>  $replace */
    private static function text(string $key, array $replace, string $locale): string
    {
        return (string) Lang::get($key, $replace, $locale);
    }
}
