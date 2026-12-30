<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Billing\Support\MigrationLocks;

/**
 * The moment up to which nothing a subscription had written is collected any more.
 *
 * `cancelNow()` ends a subscription with nothing more owed and writes the moment here. A cycle or a charge of its own that
 * was written by then is not collected again. The moment stays on the row when a new subscription takes it over, because
 * everything the new one writes comes after it.
 *
 * The column starts empty on every subscription written before it, one `cancelNow()` had ended by then included. Such a
 * subscription is collected as before until a later `cancelNow()` writes the moment.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            $table->dateTimeTz('waived_at')->nullable();
        });
    }

    public function down(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('waived_at');
        });
    }
};
