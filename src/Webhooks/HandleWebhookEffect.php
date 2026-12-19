<?php

declare(strict_types=1);

namespace Pushery\Billing\Webhooks;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Pushery\Billing\Contracts\DedupesOnReference;
use Pushery\Billing\Contracts\PreparesBeforeTheRun;
use Pushery\Billing\Contracts\WebhookEffectMiddleware;
use Pushery\Billing\Events\BillingDomainEvent;
use Pushery\Billing\Support\BillingConnection;
use Pushery\Billing\Support\Concerns\BacksOffBetweenAttempts;
use Pushery\Billing\Support\RedactedError;
use Pushery\Billing\Support\WebhookEffectLedger;
use RuntimeException;
use Throwable;

/**
 * Runs one webhook effect, on the queue, exactly once.
 *
 * One job per effect is what buys per-effect isolation: an effect that throws fails its own job and
 * retries on its own, instead of aborting every effect registered after it and 500-ing the provider.
 *
 * The order inside is the whole point — claim, run, mark handled, all in one transaction:
 *
 *   - If the effect throws, the transaction rolls back and takes the claim with it. The work is
 *     re-claimable, so the queue's retry (and `billing:webhooks:replay`) will do it again. A dedup marker
 *     recorded before running the effect is how a payment-failure notice gets lost forever: the marker
 *     survives, the mail does not, and nothing will ever send it.
 *   - The failure is then recorded outside that rolled-back transaction, so an operator can see the work
 *     the package knows it still owes.
 *   - The package's notifications are queued after the commit, so a mail is only ever really sent if the run
 *     it belongs to committed. That is what closes the other half: no duplicate mail from a run that
 *     rolled back.
 *   - For the same reason an effect never calls a provider itself. Inside this transaction its own
 *     transactions are savepoints, so a call made there holds the run open, and a rollback after it keeps
 *     what the provider did while the package forgets it. Such a call goes to a job queued after commit,
 *     or to `DB::afterCommit()`.
 *   - An effect that has to ask before it can decide implements PreparesBeforeTheRun. Its prepare() is asked
 *     before the transaction opens, and its run gets the answer as the second argument. A run that is handled
 *     already asks nothing, and an exception from prepare() fails the run like one from the effect.
 *
 * The dedup key is chosen by the effect (see DedupesOnReference), defaulting to the provider's event id inside
 * the account the delivery came from (see WebhookEffectLedger::referenceFor()).
 */
final class HandleWebhookEffect implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use BacksOffBetweenAttempts;
    use InteractsWithQueue;
    use Queueable;

    /**
     * How often a failing effect is retried before the job is marked failed. Configurable per app. With a window
     * it is 0, and `maxExceptions` counts instead.
     */
    public int $tries;

    /**
     * How many exceptions the effect may throw before the job is marked failed, where the application gives its
     * effects a window instead of a count of attempts. Null otherwise, and `tries` counts.
     */
    public ?int $maxExceptions;

    /**
     * The account the delivery came from, or '' for the platform.
     *
     * Set through forAccount() rather than the constructor: a job queued before it existed is unserialized
     * without it, and a promoted property would then stand uninitialized. Null reads as the platform.
     */
    public ?string $accountReference = null;

    /**
     * @param  class-string  $effectClass
     */
    public function __construct(
        public readonly string $effectClass,
        public readonly BillingDomainEvent $event,
        public readonly string $provider,
        public readonly string $eventId,
        public readonly ?int $deliveryId = null,
    ) {
        $config = Config::array('billing.webhooks', []);

        $tries = is_int($config['tries'] ?? null) ? $config['tries'] : 5;
        $window = $this->windowMinutes();

        // With a window a return to the queue is no attempt: the queue hands the job out until the window ends,
        // and the exceptions the effect throws are what counts. A middleware that holds an account to its share
        // can then send an effect back for as long as a burst lasts.
        $this->tries = $window === null ? $tries : 0;
        $this->maxExceptions = $window === null ? null : $tries;
        $this->onConnection(is_string($config['connection'] ?? null) ? $config['connection'] : null);
        $this->onQueue(is_string($config['queue'] ?? null) ? $config['queue'] : null);
    }

    /**
     * Until when the queue hands the job out again, where the application gives its effects a window.
     *
     * The queue reads it once, when it takes the job, so the window counts from then and not from each attempt.
     */
    public function retryUntil(): ?DateTimeInterface
    {
        $window = $this->windowMinutes();

        return $window === null ? null : Carbon::now()->addMinutes($window);
    }

    /** The same job, for a delivery that came from this account ('' for the platform). */
    public function forAccount(string $accountReference): self
    {
        $this->accountReference = $accountReference;

        return $this;
    }

    /**
     * The middleware this job runs through, as the application's `WebhookEffectMiddleware` names it.
     *
     * Asked on the worker, each time the job is about to run, so the answer can depend on the account in
     * `provider` and `accountReference`. The shipped default names none.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return Container::getInstance()->make(WebhookEffectMiddleware::class)->for($this);
    }

    /**
     * The window `billing.webhooks.retry_until_minutes` sets, in minutes, or null where the application sets none.
     *
     * Read from the configuration rather than held on the job, so a job queued before the window existed reads it
     * as every other job does.
     */
    private function windowMinutes(): ?int
    {
        $window = Config::array('billing.webhooks', [])['retry_until_minutes'] ?? null;

        return is_int($window) && $window >= 1 ? $window : null;
    }

    public function handle(WebhookEffectLedger $runs): void
    {
        $effect = Container::getInstance()->make($this->effectClass);

        if (! is_callable($effect)) {
            throw new RuntimeException("Webhook effect [{$this->effectClass}] is not invokable.");
        }

        $reference = $effect instanceof DedupesOnReference
            ? $effect->dedupReference($this->event)
            : $runs->referenceFor($this->provider, $this->eventId, $this->accountReference, $this->effectClass, $this->deliveryId);

        if ($effect instanceof PreparesBeforeTheRun && $runs->isHandled($this->provider, $reference, $this->effectClass)) {
            return; // done already, so nothing is asked for it
        }

        try {
            // Asked before the transaction opens, so a call to a provider or another service holds no connection.
            $prepared = $effect instanceof PreparesBeforeTheRun ? $effect->prepare($this->event) : null;

            BillingConnection::connection()->transaction(function () use ($runs, $effect, $reference, $prepared): void {
                if (! $runs->claim($this->provider, $reference, $this->effectClass, $this->deliveryId)) {
                    return; // another delivery (or an earlier run) already did this effect's work
                }

                if ($effect instanceof PreparesBeforeTheRun) {
                    $effect($this->event, $prepared);
                } else {
                    $effect($this->event);
                }

                $runs->markHandled($this->provider, $reference, $this->effectClass);
            });
        } catch (Throwable $e) {
            // The claim rolled back with the effect, so this records the failure fresh — outside the
            // transaction that just died — and then lets the queue retry the job.
            //
            // Redacted, because the run table holds nobody and no erasure reaches it, while the message of a
            // failed insert carries the row it was writing. The full message travels with the rethrow.
            $runs->markFailed($this->provider, $reference, $this->effectClass, RedactedError::of($e), $this->deliveryId);

            throw $e;
        }
    }
}
