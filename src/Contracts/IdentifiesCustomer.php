<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

/**
 * A domain event that names the customer it is about: by the provider's customer id, or by the key of the billable
 * model where the package bills the cycles itself and its engine raises the event.
 *
 * It exists so the package can attribute a stored webhook delivery to an owner. That matters for one
 * reason above all: the raw payload the receiver keeps carries the customer's personal data — their email,
 * their name, their billing address, the last four digits of their card. An erasure request has to be able
 * to find that, and a delivery with no owner is personal data nobody can reach.
 */
interface IdentifiesCustomer
{
    public string $customerReference { get; }
}
