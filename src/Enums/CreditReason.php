<?php

declare(strict_types=1);

namespace Pushery\Billing\Enums;

/**
 * Why an owner's credit balance moved.
 *
 * The balance is a running total and says only what somebody has. Every movement carries one of these, so
 * the balance can always be taken apart into the events that produced it — which is what a support agent
 * needs when a customer disputes a figure, and what an auditor needs when the balance is the only trace a
 * refund or a proration left behind.
 *
 * Every case here has a producer. That is deliberate and worth keeping: a reason nobody writes reads as a
 * movement class the system supports, so a caller picks it, and the value quietly means "somebody once
 * planned this" rather than "this happened". Add a case together with the code that writes it, never ahead
 * of it — the local billing engine will bring its own when it offsets an order against a balance.
 */
enum CreditReason: string
{
    /**
     * Unused time on a plan the owner swapped away from, credited back.
     *
     * Written by CreditBalanceProrationStrategy. It is the movement most likely to be questioned, because
     * it appears without the customer doing anything they would recognize as a purchase.
     */
    case ProrationCredit = 'proration_credit';

    /** A paid add-on that grants spendable balance rather than metered units. Written by CreditAddonPurchase. */
    case AddonTopup = 'addon_topup';

    /**
     * A balance-granting add-on taken back — a refund, a chargeback, or an admin clawback.
     *
     * Written by AddonRefunds as a debit, so the entry is negative. It is a separate case from the top-up
     * rather than a negative top-up because the two answer different questions: one is what the customer
     * bought, the other is what was undone, and a report that could not tell them apart would show a
     * refunded add-on as never having been sold.
     */
    case AddonReversal = 'addon_reversal';

    /**
     * A reversal given back, because the chargeback that caused it was taken back by the bank.
     *
     * Written by AddonRefunds as a credit. A separate case rather than a top-up for the reason AddonReversal is: the
     * customer bought nothing new, and a report that counted it as a sale would show the add-on sold twice.
     */
    case AddonReversalUndone = 'addon_reversal_undone';

    /**
     * Credit spent against a due billing cycle, so the customer is charged only the remainder.
     *
     * Written by the local billing engine. It is the one movement that makes the balance go down for a
     * reason the customer asked for — the other debit, a reversal, happens to them. Keeping the two apart
     * is what lets a support agent tell "they used their credit" from "we took it back".
     */
    case ChargeOffset = 'charge_offset';

    /**
     * A charge offset given back because the cycle it was spent on was never collected.
     *
     * Written by the local billing engine when the provider refuses the remainder. The credit is spent
     * before the charge on purpose — deciding a figure and debiting it after a provider round trip lets two
     * cycles for the same owner spend the same balance twice — so a refusal has to return it, and this is
     * the entry that says so.
     *
     * The same entry gives the credit back of every order closed uncollected because `cancelNow()` waived
     * it, the open charges that `cancelNow()` closes itself included.
     *
     * A separate case rather than a positive ChargeOffset, for the reason AddonReversal is separate from
     * AddonTopup: "they used their credit" and "the attempt failed, here it is back" are different answers,
     * and a report that netted them would show a dunning customer as having spent nothing.
     */
    case ChargeOffsetReturned = 'charge_offset_returned';

    /**
     * Credit the provider applied to an invoice it raised, brought back onto this ledger.
     *
     * A driver with a customer balance mirrors a credit onto the provider so it reduces the next invoice
     * automatically. The provider then spends it on its own, and this is the entry that tells the ledger —
     * which this package calls its source of truth — that the money is gone.
     *
     * A separate case rather than a ChargeOffset, for the reason ChargeOffsetReturned is separate from
     * ChargeOffset: one is credit this package decided to spend and the other is credit it learned had been
     * spent. A reconciliation that netted them could not tell an installation whose provider consumes the
     * balance from one whose local engine does, and those are different lanes with different evidence.
     */
    case ProviderInvoiceOffset = 'provider_invoice_offset';

    /**
     * A reward the application grants a customer for bringing in another customer.
     *
     * Written by ReferralRewards, once per referral. The reward pays for the referral, a service the customer
     * renders the seller, so it does not reduce the price of anything the seller supplies: the invoice it is
     * spent on carries its full price and its full tax, and the reward settles part of the amount due, like
     * any other credit (Abschn. 10.3 Abs. 2 UStAE). A discount on the customer's own purchases is a different
     * thing in tax terms and is not written with this reason.
     */
    case ReferralReward = 'referral_reward';

    /**
     * Whether a movement for this reason has money or an invoice behind it — the ones the books can
     * state today.
     *
     * Every reason but one does. {@see self::ProrationCredit} does not: unused time on a swapped plan
     * becomes spendable balance with no payment and no credit note, so booking it as a liability
     * would create one against nothing. A {@see self::ReferralReward} does, because the seller owes it
     * for the referral it pays for.
     *
     * It lives on the reason because two places ask it. {@see CreditMovement::booksAgainstMoney()}
     * asks it of a movement about to be booked, and {@see CreditConsumption::unpaidShare()} asks it
     * of a credit a spend consumed, to size the correction that spend owes. Held in both, the two
     * would eventually disagree about one case — and the case they would disagree about is the one
     * where a tax correction is either raised or not.
     */
    public function booksAgainstMoney(): bool
    {
        return $this !== self::ProrationCredit;
    }
}
