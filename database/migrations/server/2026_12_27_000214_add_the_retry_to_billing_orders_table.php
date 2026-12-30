<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Billing\Support\MigrationLocks;

/**
 * The dunning ladder of a charge of its own that failed and that no subscription of its owner collects.
 *
 * `retry_since` says since when the ladder runs, and `retry_at` when a run tries the charge again. An empty `retry_at`
 * beside a filled `retry_since` means the last rung has passed. The next migration indexes `retry_at`.
 *
 * Both stay empty on every order written before these columns. A charge that had already failed before the update is not
 * tried on a ladder, so nobody is debited for an amount they no longer expect.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_orders', function (Blueprint $table): void {
            $table->dateTimeTz('retry_since')->nullable();
            $table->dateTimeTz('retry_at')->nullable();
        });
    }

    public function down(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_orders', function (Blueprint $table): void {
            $table->dropColumn(['retry_since', 'retry_at']);
        });
    }
};
