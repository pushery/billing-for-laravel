<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Billing\Support\MigrationLocks;

/**
 * Which chargeback failed a cycle that the dunning collects again.
 *
 * A chargeback of a cycle whose period still runs fails the cycle, and the dunning collects it again under a payment of
 * its own, which takes the place of the one the chargeback took back. A reversal of the chargeback has to find the cycle
 * all the same, so the engine writes the provider's id of the chargeback here, or the payment's id where the provider
 * named no chargeback, and clears it once the reversal is handled. The next migration indexes it.
 *
 * Null on every order no chargeback reached, and on one reached before this column. Such a cycle is still found by its
 * payment while the dunning has not collected it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_orders', function (Blueprint $table): void {
            $table->string('chargeback_reference')->nullable();
        });
    }

    public function down(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_orders', function (Blueprint $table): void {
            $table->dropColumn('chargeback_reference');
        });
    }
};
