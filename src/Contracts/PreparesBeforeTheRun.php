<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

use Pushery\Billing\Events\BillingDomainEvent;

/**
 * A webhook effect that asks something before the transaction of its run, and decides with the answer inside it.
 *
 * Every effect runs in one transaction with its claim and the mark that it is handled, so a provider or another
 * service asked inside it holds a database connection open for as long as the call takes, and behind a pool in
 * transaction mode a server connection with it. An effect whose decision needs such an answer asks in prepare(),
 * which the job calls before it opens the transaction, and gets the answer as the second argument of its run:
 *
 *     public function prepare(BillingDomainEvent $event): mixed
 *     {
 *         return $this->orders->holdsStandFor($event);
 *     }
 *
 *     public function __invoke(AccountPaymentChanged $change, mixed $holdsStand): void
 *     {
 *         // decide with $holdsStand, and write inside the run
 *     }
 *
 * prepare() only reads. It is asked again on every attempt of the job, and not for a run that is already handled. An
 * exception from it fails the run as one from the effect does: the failure is recorded, the queue retries the job,
 * and `billing:webhooks:replay --failed` finds it. The answer is handed over in memory, to the run of the same attempt.
 */
interface PreparesBeforeTheRun
{
    /**
     * What the run needs to know, asked outside its transaction.
     *
     * @return mixed whatever the effect reads in its run, handed to its `__invoke()` unchanged, so only the effect knows its type
     */
    public function prepare(BillingDomainEvent $event): mixed;
}
