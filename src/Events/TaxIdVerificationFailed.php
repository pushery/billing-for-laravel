<?php

declare(strict_types=1);

namespace Pushery\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;

/**
 * A buyer's tax ID turned out not to be registered.
 *
 * The charge is reversed on a tax ID's format, before the register has been asked, so a sale can have gone out
 * without tax under a number the register does not know, and then the platform can owe the tax it did not charge.
 * `reverseChargeInvoices` holds the provider references of this owner's invoices issued with the charge reversed
 * under that number, which are the ones to look at again. It can be empty: a one-off checkout without an invoice
 * record can have gone out under the number too.
 *
 * Raised inside a transaction, it reaches its listeners when that transaction commits, the outermost one
 * included: a listener reads what has been written, and a run that rolls back raises nothing.
 */
final readonly class TaxIdVerificationFailed implements BillingDomainEvent, ShouldDispatchAfterCommit
{
    use SerializesModels;

    /**
     * @param  list<string>  $reverseChargeInvoices
     */
    public function __construct(
        public Model $owner,
        public string $type,
        public string $value,
        public array $reverseChargeInvoices,
    ) {}
}
