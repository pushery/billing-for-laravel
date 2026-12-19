<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Billing\Support\BillingSchema;

/**
 * That a correction of an invoice's tax rate was announced, and at which rate of the period's last day.
 *
 * One row per invoice and rate, written when `TaxRateCorrectionFound` went out. `rate_bps` is the rate the dated history
 * gave the last day of the invoiced period at that moment. The same rate is not announced again; a rate the history
 * learns later for that day is another correction, and it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->boundTheLock();

        try {
            Schema::create('billing_tax_rate_correction_notices', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('invoice_id')->constrained('billing_invoices')->cascadeOnDelete();
                $table->unsignedInteger('rate_bps');
                $table->dateTimeTz('announced_at');
                // With their zone on PostgreSQL and as a DATETIME on MySQL, like every moment of the package's tables.
                $table->dateTimeTz('created_at')->nullable();
                $table->dateTimeTz('updated_at')->nullable();

                // It leads with the invoice, so it is the index of the foreign key as well, and the sweep reads the
                // notices of the invoices it found through it.
                $table->unique(['invoice_id', 'rate_bps'], BillingSchema::indexName('billing_tax_rate_correction_notices_unique'));
            });
        } finally {
            $this->releaseTheBound();
        }
    }

    public function down(): void
    {
        $this->boundTheLock();

        try {
            Schema::dropIfExists('billing_tax_rate_correction_notices');
        } finally {
            $this->releaseTheBound();
        }
    }

    /**
     * Bounds the wait for the lock the foreign key takes on billing_invoices, and how long a statement may hold it.
     *
     * Creating or dropping a foreign key locks the table it references against writes. A migration that waits for that
     * lock queues every later query on the table behind it, so it gives up after three seconds instead and can be run
     * again. On PostgreSQL both bounds end with the migration's transaction.
     */
    private function boundTheLock(): void
    {
        $connection = Schema::getConnection();

        if ($connection->getDriverName() === 'pgsql') {
            $connection->statement("SET LOCAL lock_timeout = '3s'");
            $connection->statement("SET LOCAL statement_timeout = '30s'");
        }

        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->statement('SET SESSION lock_wait_timeout = 3');
        }
    }

    /** MySQL has no setting that ends with a transaction, so the session gets its own bound back for what runs next. */
    private function releaseTheBound(): void
    {
        $connection = Schema::getConnection();

        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->statement('SET SESSION lock_wait_timeout = DEFAULT');
        }
    }
};
