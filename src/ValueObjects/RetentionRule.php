<?php

declare(strict_types=1);

namespace Pushery\Billing\ValueObjects;

use Pushery\Billing\Enums\RetentionAction;
use Pushery\Billing\Enums\RetentionClock;
use Pushery\Billing\Enums\RetentionExecutor;

/**
 * One retention rule: what is held, for how long, on whose authority, counted from when, and what happens
 * at the end.
 *
 * The authority is carried as a value rather than left in a comment on purpose. A period without a stated
 * reason is a number somebody will eventually shorten because it looks arbitrary — and the person
 * shortening it will be right that it looks arbitrary and wrong about the consequence. It is also exactly
 * what an audit asks for, so keeping it beside the number means the answer is derived rather than
 * remembered.
 */
final readonly class RetentionRule
{
    public function __construct(
        /** The table, or a field within one, this rule governs. */
        public string $object,
        public RetentionAction $action,
        public RetentionClock $clock,
        /**
         * How long, in days. Null where the clock has no period — a record that goes with its subject, or
         * one that must never have been kept at all.
         */
        public ?int $days,
        /**
         * A translation key naming the authority for this period. A KEY, not the text: the authority is a
         * jurisdiction's answer, and the core must not carry one country's statutes in its own strings.
         */
        public string $basisKey,
        /**
         * For a scrub, the columns whose contents go. Empty for every other action.
         *
         * Typed as literal strings because they are interpolated into a query by name — a column name
         * cannot be bound as a parameter, so requiring a literal keeps that safe by construction.
         *
         * @var list<literal-string>
         */
        public array $columns = [],
        /**
         * Which mechanism actually carries this rule out.
         *
         * Nullable because a consumer's own rule predates this field and because "nobody said" is a real
         * state worth being able to see — it is exactly the state two shipped rules were in, declared and
         * executed by nothing. Every rule this package ships names its executor.
         */
        public ?RetentionExecutor $executor = null,
        /**
         * Tables whose rows keep a row of this one in place: the table, and its column that names the row.
         *
         * A row such a record still points at has not expired, however old it is, unless that record
         * leaves in the same run. The time pruner leaves it where it is, so the foreign key between the two is
         * never asked to refuse the deletion.
         *
         * Typed as literal strings because both are interpolated into a query by name.
         *
         * @var array<literal-string, literal-string>
         */
        public array $referencedBy = [],
        /**
         * For a scrub, after how many days the row itself goes, counted on the same clock. The row never goes
         * before its columns are emptied, so the later of the two windows decides. Null keeps the row.
         */
        public ?int $rowDays = null,
        /** For a scrub with a row window, a translation key naming the authority for that window. */
        public ?string $rowBasisKey = null,
    ) {}

    /** Whether this rule describes a duty to discard rather than a period to wait out. */
    public function isImmediate(): bool
    {
        return $this->clock === RetentionClock::Immediate;
    }
}
