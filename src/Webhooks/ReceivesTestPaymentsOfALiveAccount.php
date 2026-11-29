<?php

declare(strict_types=1);

namespace Pushery\Billing\Webhooks;

/**
 * A webhook effect that takes the report of a payment a live account made in test mode.
 *
 * A live account reached through an OAuth access token can also make payments in test mode, such as a probe before a
 * shop goes live, and its webhooks report them as an AccountPaymentChanged like any other payment. No money moved, so
 * the effect registry hands such a report only to an effect that implements this. Every other effect of the event, an
 * order's placement or a receipt, never reads a test payment as the payment of a live charge.
 */
interface ReceivesTestPaymentsOfALiveAccount {}
