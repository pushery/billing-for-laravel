<?php

declare(strict_types=1);

namespace Pushery\Billing\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Pushery\Billing\Contracts\PaymentRails;
use Pushery\Billing\Contracts\ReadsRefunds;
use Pushery\Billing\Events\BillingDomainEvent;
use Pushery\Billing\Events\SecondPaymentRefunded;
use Pushery\Billing\Events\SecondPaymentRefundFailed;
use Pushery\Billing\Exceptions\SecondPaymentRefundRefused;
use Pushery\Billing\Support\BillingManager;
use Pushery\Billing\Support\Concerns\BacksOffBetweenAttempts;
use Pushery\Billing\ValueObjects\Money;
use Pushery\Billing\ValueObjects\RefundState;
use Throwable;

/**
 * Refunds the payment that paid a period a second time, once the bank reversed the chargeback of the first.
 *
 * The engine decides the refund inside the transaction that handles the reversal, and a provider is never called from
 * inside one. So the refund is a job that runs after the transaction commits, with the waits every provider job here
 * uses. The key it hands the provider names the chargeback, so a retry collapses onto the refund already made for as
 * long as the provider remembers the key, an hour at Mollie and a day at Stripe. An attempt can come later than that,
 * from a queue that stood still or from `queue:retry`. So each one looks for the key among the refunds of the payment
 * first, where the rails can read them.
 *
 * {@see SecondPaymentRefunded} names a refund the provider accepted. One it refuses fails the job, and the queue tries
 * again. A refund the queue has given up on is a failed job, {@see SecondPaymentRefundFailed} names it, and the period
 * stays paid twice until somebody refunds it.
 */
final class RefundSecondPayment implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use BacksOffBetweenAttempts;
    use InteractsWithQueue;
    use Queueable;

    /** The start of the key the provider receives with the refund, followed by the chargeback. */
    public const string KEY = 'chargeback-reversed:';

    /** How often the refund is retried before the job is marked failed. The webhook setting, shared. */
    public int $tries;

    public function __construct(
        /** The driver that collected the payment. */
        public readonly string $provider,
        /** The payment that paid the period the second time. */
        public readonly string $paymentReference,
        public readonly int $amountMinor,
        public readonly string $currency,
        /** The chargeback the bank reversed. */
        public readonly string $chargebackReference,
        /** The key of the billable model that paid twice, or null on a job an earlier release put on the queue. */
        public readonly ?string $customerReference = null,
        /** The morph class of that model, or null on a job an earlier release put on the queue. */
        public readonly ?string $ownerType = null,
    ) {
        $config = Config::array('billing.webhooks', []);

        $this->tries = is_int($config['tries'] ?? null) ? $config['tries'] : 5;
        $this->onConnection(is_string($config['connection'] ?? null) ? $config['connection'] : null);
        $this->onQueue(is_string($config['queue'] ?? null) ? $config['queue'] : null);
    }

    public function handle(BillingManager $manager): void
    {
        $rails = $manager->driver($this->provider)->rails();
        $amount = new Money($this->amountMinor, $this->currency);
        $made = $this->madeBefore($rails);

        if ($made instanceof RefundState) {
            $this->accepted($made->amount ?? $amount, $made->reference);

            return;
        }

        $result = $rails->refund($this->paymentReference, $amount, $this->key());

        if (! $result->successful) {
            throw new SecondPaymentRefundRefused($this->paymentReference, $result->failureMessage ?? $result->failureCode);
        }

        $this->accepted($result->amount, $result->reference);
    }

    /**
     * Name the refund the queue has given up on, and whether the provider refused it or the last attempt left it open.
     */
    public function failed(?Throwable $exception = null): void
    {
        $refusal = $exception instanceof SecondPaymentRefundRefused ? $exception : null;

        $this->announce(new SecondPaymentRefundFailed(
            $this->customerReference ?? '',
            new Money($this->amountMinor, $this->currency),
            $this->paymentReference,
            $this->chargebackReference,
            $refusal instanceof SecondPaymentRefundRefused,
            $refusal?->reason,
            $this->ownerType ?? null,
        ));
    }

    /**
     * The refund an earlier attempt made and whose answer was lost, where the rails can read the refunds of a payment.
     * One that failed or was canceled moved no money, so it is none.
     */
    private function madeBefore(PaymentRails $rails): ?RefundState
    {
        return $rails instanceof ReadsRefunds
            ? array_find($rails->refundsOf($this->paymentReference), fn (RefundState $refund): bool => $refund->key === $this->key() && $refund->standing())
            : null;
    }

    private function key(): string
    {
        return self::KEY.$this->chargebackReference;
    }

    private function accepted(Money $amount, string $refundReference): void
    {
        $this->announce(new SecondPaymentRefunded(
            $this->customerReference ?? '',
            $amount,
            $this->paymentReference,
            $refundReference,
            $this->chargebackReference,
            $this->ownerType ?? null,
        ));
    }

    /**
     * Raise an event about the refund, and report what a listener throws. Thrown on, it would fail the job, and the
     * queue would ask the provider again for a refund it has accepted.
     */
    private function announce(BillingDomainEvent $event): void
    {
        try {
            Event::dispatch($event);
        } catch (Throwable $unheard) {
            $container = Container::getInstance();

            if ($container->bound(ExceptionHandler::class)) {
                $container->make(ExceptionHandler::class)->report($unheard);
            }
        }
    }
}
