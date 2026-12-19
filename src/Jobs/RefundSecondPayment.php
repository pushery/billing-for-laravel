<?php

declare(strict_types=1);

namespace Pushery\Billing\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Config;
use Pushery\Billing\Support\BillingManager;
use Pushery\Billing\Support\Concerns\BacksOffBetweenAttempts;
use Pushery\Billing\ValueObjects\Money;
use RuntimeException;

/**
 * Refunds the payment that paid a period a second time, once the bank reversed the chargeback of the first.
 *
 * The engine decides the refund inside the transaction that handles the reversal, and a provider is never called from
 * inside one. So the refund is a job that runs after the transaction commits, with the waits every provider job here
 * uses. The key it hands the provider names the chargeback, so a retry collapses onto the refund already made. A refund
 * the provider refuses fails the job, and the queue tries it again. One that fails for good is a failed job, and the
 * period stays paid twice until somebody refunds it.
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
    ) {
        $config = Config::array('billing.webhooks', []);

        $this->tries = is_int($config['tries'] ?? null) ? $config['tries'] : 5;
        $this->onConnection(is_string($config['connection'] ?? null) ? $config['connection'] : null);
        $this->onQueue(is_string($config['queue'] ?? null) ? $config['queue'] : null);
    }

    public function handle(BillingManager $manager): void
    {
        $result = $manager->driver($this->provider)->rails()->refund(
            $this->paymentReference,
            new Money($this->amountMinor, $this->currency),
            self::KEY.$this->chargebackReference,
        );

        if (! $result->successful) {
            throw new RuntimeException("The provider refused to refund {$this->paymentReference}, which paid a period a second time.");
        }
    }
}
