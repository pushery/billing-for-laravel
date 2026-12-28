<?php

declare(strict_types=1);

namespace Pushery\Billing\Invoicing\Guards;

use DateTimeInterface;
use Pushery\Billing\Models\InvoiceRecord;
use RuntimeException;

/**
 * An issued invoice does not change. This refuses the update that would change it.
 *
 * ## Why this one takes the record where its siblings take values
 *
 * A deliberate exception, not an oversight. The rule is not about a value but about a difference: what this
 * row holds now against what it held when it was loaded. `isDirty()` and `getRawOriginal()` are the seams
 * that answer it, and reproducing them by handing in two snapshots would move the same comparison outside
 * and give a caller the chance to hand in a pair that agrees.
 *
 * ## Three comparisons, and two of them cannot use `isDirty()`
 *
 * The scalars can: `isDirty()` is a reliable, engine-neutral comparison for them, and the frozen set is
 * `InvoiceRecord::FROZEN_SCALARS` — one list, read here and by everything else that has to know it.
 *
 * `lines` and `seller` are JSON columns cast to arrays, and `isDirty()` compares the decoded arrays with
 * `===`, which is strict about key order and about `19` against `19.0`. A provider engine re-serializes the
 * same content in its own way — a MySQL JSON round-trip reorders keys and is not byte-identical to PHP's
 * `json_encode` — so a faithful re-persist of unchanged lines would falsely trip. They are compared decoded
 * with a loose inequality instead, which catches a real edit while ignoring that noise.
 *
 * `seller` and `buyer`, the two parties, are frozen from the moment they name somebody. Their names, addresses
 * and VAT ids are mandatory on the document, and a reverse-charge invoice rests on the buyer's VAT id; an
 * issued document is corrected by a document of its own that refers to it, never by rewriting it. A party
 * that is still empty may be filled once. A buyer is empty on a credit note persisted before the invoice it
 * corrects, which takes the invoice's when that arrives. A seller is empty on a document written before the
 * package froze one, or while the application could not name one. A stored seller without a name counts as
 * empty as well, except on a settlement ({@see InvoiceRecord::namesASeller()}).
 */
final class ImmutableIssuedInvoiceGuard
{
    /** The JSON columns compared by decoded content rather than by their encoded string. */
    public const array FROZEN_JSON = ['lines', 'seller'];

    /** @throws RuntimeException naming the column that tried to change */
    public function assertUnchanged(InvoiceRecord $invoice): void
    {
        foreach (InvoiceRecord::FROZEN_SCALARS as $field) {
            if ($invoice->isDirty($field) && ! $this->sameMoment($invoice->getOriginal($field), $invoice->getAttribute($field))) {
                throw $this->refusal($field);
            }
        }

        foreach (self::FROZEN_JSON as $field) {
            $stored = $this->storedJson($invoice, $field);

            if ($field === 'seller' && (in_array($stored, [null, []], true) || ! $invoice->namesASeller($stored))) {
                continue;
            }

            if ($stored != $invoice->getAttribute($field)) {
                throw $this->refusal($field);
            }
        }

        $buyer = $this->storedJson($invoice, 'buyer');

        // Loose on purpose, like the comparison above: an empty buyer may be filled, and the same buyer in another
        // key order is no change.
        if (! in_array($buyer, [null, [], $invoice->getAttribute('buyer')])) {
            throw $this->refusal('buyer');
        }
    }

    /**
     * Whether two values are one moment however each is written. On PostgreSQL a moment is written with its
     * offset and read back in the server's own notation, so the text of an unchanged `issued_at` differs.
     *
     * @param  mixed  $original  the attribute as it was loaded, in whatever notation the driver wrote it
     * @param  mixed  $current  the attribute as the application set it, of whatever type it assigned
     */
    private function sameMoment(mixed $original, mixed $current): bool
    {
        return $original instanceof DateTimeInterface && $current instanceof DateTimeInterface && $original->getTimestamp() === $current->getTimestamp();
    }

    /**
     * A JSON column as it was loaded, decoded, or null where it held nothing.
     *
     * @return mixed the column as it was loaded, decoded, whatever its JSON held
     */
    private function storedJson(InvoiceRecord $invoice, string $field): mixed
    {
        $raw = $invoice->getRawOriginal($field);

        return is_string($raw) ? json_decode($raw, true) : null;
    }

    private function refusal(string $field): RuntimeException
    {
        return new RuntimeException(
            "An issued invoice is immutable; '{$field}' cannot change after it is recorded."
        );
    }
}
