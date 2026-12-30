<?php

declare(strict_types=1);

namespace Pushery\Billing\Webhooks\Effects;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Pushery\Billing\Contracts\CustomerDirectory;
use Pushery\Billing\Contracts\DedupesOnReference;
use Pushery\Billing\Contracts\DunningNotifier;
use Pushery\Billing\Enums\AuditSource;
use Pushery\Billing\Enums\ToastLevel;
use Pushery\Billing\Events\BillingDomainEvent;
use Pushery\Billing\Events\PaymentFailed;
use Pushery\Billing\Models\Order;
use Pushery\Billing\Models\Subscription;
use Pushery\Billing\Support\BillingEventLog;
use Pushery\Billing\Support\OwnerToast;
use Pushery\Billing\Support\WaivedOrders;
use RuntimeException;

/**
 * Sends the dunning notice on a failed payment. The effect itself is pure — resolve the owner, notify.
 * The once-per-invoice guarantee lives in the delivery machinery (HandleWebhookEffect claims, runs and
 * marks in one transaction), which is what lets a failed send be retried instead of being lost: with
 * "notified" recorded before sending, an SMTP hiccup would mean the notice was never sent and never would
 * be.
 *
 * It dedups on the invoice, not the delivery: a provider mints a fresh event id for every retry of the
 * same failing invoice, so deduping on the event id would mail the customer once per retry.
 *
 * Nobody is told about the failed payment of a waived order, one `cancelNow()` ended with nothing more owed
 * ({@see Order::isWaived()}). It is logged instead.
 */
final readonly class SendDunningNotice implements DedupesOnReference
{
    public function __construct(
        private CustomerDirectory $directory,
        private DunningNotifier $notifier,
        private BillingEventLog $log,
        private OwnerToast $toasts,
    ) {}

    public function __invoke(PaymentFailed $event): void
    {
        $owner = $this->directory->ownerForReference($event->customerReference);

        if (! $owner instanceof Model) {
            return;
        }

        $order = Order::model()::query()->where('payment_reference', $event->reference)->first();

        if ($order instanceof Order) {
            $waiver = WaivedOrders::waiverOf($order);

            // `cancelNow()` ended the subscription with nothing more owed, so the customer is asked for nothing.
            if ($waiver instanceof Subscription) {
                Log::info('billing: no dunning notice for a payment of a subscription ended with nothing more owed', [
                    'subscription' => $waiver->getKey(),
                    'order' => $order->id,
                ]);

                return;
            }
        }

        $this->notifier->paymentFailed($owner, $event->amount, $event->reference);

        // The toast rides with the mail, under the same once-per-invoice claim — never on its own schedule.
        // Dunning is the one message a customer must not receive twice, and a second delivery path with its
        // own dedup would be a second chance to get that wrong. Both leave only once the run commits.
        $this->toasts->notify($owner, 'billing::account.toast.payment_failed', ToastLevel::Danger);

        $this->log->record('dunning.notice_sent', $owner, [
            'invoice' => $event->reference,
            'amount' => $event->amount->minorUnits,
            'currency' => $event->amount->currency,
        ], AuditSource::Webhook);
    }

    /** Once per failing invoice — never once per provider retry of it. */
    public function dedupReference(BillingDomainEvent $event): string
    {
        if (! $event instanceof PaymentFailed) {
            throw new RuntimeException('SendDunningNotice only handles PaymentFailed events.');
        }

        return $event->reference;
    }
}
