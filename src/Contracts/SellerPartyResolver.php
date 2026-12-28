<?php

declare(strict_types=1);

namespace Pushery\Billing\Contracts;

use Pushery\Billing\Enums\SellerOfRecordPosture;
use Pushery\Billing\Invoicing\Party;
use Pushery\Billing\Models\InvoiceRecord;

/**
 * Who is named as the seller on a document — a different question from the seller-of-record posture.
 *
 * The posture ({@see SellerOfRecordPosture}) answers which role the platform plays;
 * this answers which concrete party — name, address, tax ids — that role resolves to. They are one decision
 * seen twice, so the resolved party must agree with the frozen posture: when the platform is the deemed
 * supplier the seller is the platform itself, and when it merely arranges or the merchant sells in their own
 * name the seller is the merchant. A document that named the merchant as seller under a deemed-supplier
 * posture would let a creator face the buyer as the seller — the exact thing the deemed-supplier rule exists
 * to prevent.
 *
 * The default resolves the platform, so a single-seller install renders exactly as before. A marketplace
 * consumer binds a resolver that returns the merchant where the posture calls for it.
 *
 * ## When it is asked
 *
 * As a document is written, and its answer is frozen onto the document. At that moment the document is not stored
 * yet and has no id, so a resolver looks the party up by what the document states, such as `owner_type`,
 * `owner_id` or, on a document of a routed sale, `settled_charge_reference`. A lookup by its key, or through a
 * relation that needs the key, finds nothing. A resolver that throws, or an answer that is not UTF-8, is reported,
 * and the document is written without a seller. An answer without a name counts as none: nothing is frozen.
 *
 * A document that names no seller asks again on every rendering, and so does `billing:invoices:freeze-seller`,
 * which writes the answer onto it, or writes nothing and fails where the answer has no name.
 */
interface SellerPartyResolver
{
    public function sellerFor(InvoiceRecord $invoice): Party;
}
