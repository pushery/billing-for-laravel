<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Billing\Support\BillingSchema;
use Pushery\Billing\Support\MigrationLocks;

/**
 * The index a reversed chargeback finds the cycle it failed by.
 *
 * The orders table is written on every billed cycle, so the index is built without stopping those writes. On PostgreSQL
 * that is `CREATE INDEX CONCURRENTLY`, which cannot run inside a transaction: this migration runs outside the one Laravel
 * would open, and is apart from the one that adds the column, which needs its transaction to bound its lock. A concurrent
 * build that fails leaves an invalid index of the same name behind, which the planner never reads and which `IF NOT
 * EXISTS` would take for the finished one, so whatever stands under the name goes first and running the migration again
 * builds the index. MySQL adds an index in place while writes go on, and the wait for the table's metadata lock is
 * bounded. SQLite builds it plainly.
 */
return new class extends Migration
{
    private const string INDEX = 'billing_orders_chargeback_idx';

    /** @var list<string> */
    private const array COLUMNS = ['chargeback_reference'];

    /** PostgreSQL refuses a concurrent build inside a transaction. */
    public $withinTransaction = false;

    public function up(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'pgsql') {
            $grammar = $connection->getQueryGrammar();
            $name = BillingSchema::indexName(self::INDEX);

            // On a first run nothing stands under the name, and the drop changes nothing.
            $connection->statement('drop index concurrently if exists '.$grammar->wrap($name));

            $connection->statement(sprintf(
                'create index concurrently if not exists %s on %s (%s)',
                $grammar->wrap($name),
                $grammar->wrapTable('billing_orders'),
                $grammar->columnize(self::COLUMNS),
            ));

            return;
        }

        MigrationLocks::bound();

        Schema::table('billing_orders', function (Blueprint $table): void {
            $table->index(self::COLUMNS, BillingSchema::indexName(self::INDEX));
        });
    }

    public function down(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'pgsql') {
            $connection->statement('drop index concurrently if exists '.$connection->getQueryGrammar()->wrap(BillingSchema::standingIndexName('billing_orders', self::INDEX)));

            return;
        }

        MigrationLocks::bound();

        Schema::table('billing_orders', function (Blueprint $table): void {
            $table->dropIndex(BillingSchema::standingIndexName('billing_orders', self::INDEX));
        });
    }
};
