<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

/**
 * An event the package's own engine can raise, which then names the type of the billable model beside its key.
 *
 * A provider reports an event under its own customer id, and {@see IdentifiesCustomer} carries that id, which is unique.
 * Where the package bills the cycles itself and its engine raises the event, the same property carries the key of the
 * billable model, and two billable models can share a key. The type says which of them is meant.
 */
interface NamesTheOwnerType
{
    /** The morph class of the model `customerReference` is the key of, or null where that is a provider's customer id. */
    public ?string $ownerType { get; }
}
