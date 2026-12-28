<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

use Pushery\Billing\Models\SubscriptionItem;
use Pushery\Billing\ValueObjects\BillingPeriod;

/**
 * What one subscription line is called on the document of a billing cycle.
 *
 * Without it a line is named after its key in the catalog: the label of the tier, the add-on or the meter, in the
 * language of the document. A line priced by a resolver of the application's own often needs more than that name, so
 * the resolver may say what the line is.
 *
 * The class asked is the one the line names in its `preprocessor` column, for a fixed line as for a metered one, and
 * the bound {@see CycleAmountResolver} where the line names none. Either is asked only where it implements this
 * contract.
 *
 * The text freezes into the order and into its invoice, so it cannot be corrected afterwards. The preview of the next
 * invoice prices the same lines and asks as well, so an implementation answers the same for the same input and changes
 * nothing.
 *
 * ## An implementation that throws
 *
 * Nothing catches it here. The run of the engine logs "billing: a due cycle could not be processed" with the message,
 * charges that subscription nothing, goes on with the others and tries it again at the next run. The announcement of a
 * direct debit logs its failure the same way. A preview of the next invoice passes the exception on to its caller.
 */
interface CycleLineDescriber
{
    /**
     * The text of the line in the language `$locale`, or null to name the line from the catalog.
     *
     * An answer of white space alone counts as null. A text longer than 255 characters, the width of the column, is
     * cut.
     */
    public function describe(SubscriptionItem $item, BillingPeriod $period, string $locale): ?string;
}
