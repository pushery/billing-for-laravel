<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Pushery\Billing\ValueObjects\UpcomingInvoicePreview;

/**
 * The notification the reminder before the end of a trial is sent as.
 *
 * Unbound, the package's own notifier sends `TrialEndingNotification`. An application whose reminder says more, such as
 * the last day of a trial that ends at the first moment of the day it charges, or an amount its own billing counts,
 * binds an implementation, and the reminder is the notification it makes. The package still decides the day the
 * reminder goes out, its recipients and its language (`AddressesTrialReminders`), and marks it sent once for each end
 * of the trial.
 *
 * Asked once per reminder, with the owner whose trial ends. The run that sends the reminder marks it sent in the same
 * transaction, so a notification that queues does so after the commit, as the package's own does.
 */
interface MakesTrialReminders
{
    /**
     * @param  DateTimeInterface  $endsAt  the end of the trial, in the owner's zone
     * @param  UpcomingInvoicePreview|null  $firstCharge  the charge that follows the trial where the driver previews
     *                                                    it, its day in the owner's zone
     * @param  bool  $ownerHasPaymentMethod  whether the owner has a payment method on file, which the recipients act
     *                                       for
     */
    public function reminder(Model $owner, DateTimeInterface $endsAt, ?UpcomingInvoicePreview $firstCharge, bool $ownerHasPaymentMethod): Notification;
}
