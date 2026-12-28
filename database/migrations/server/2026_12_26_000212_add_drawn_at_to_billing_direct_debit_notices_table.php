<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Billing\Support\MigrationLocks;

/**
 * When the debit of a notice was claimed.
 *
 * A notice that names an order announces one debit of that order's charge, and `drawn_at` says that it has been used.
 * The notices of a subscription's cycles name no order and keep it null.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_direct_debit_notices', function (Blueprint $table): void {
            $table->dateTimeTz('drawn_at')->nullable()->after('announced_at');
        });
    }

    public function down(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_direct_debit_notices', function (Blueprint $table): void {
            $table->dropColumn('drawn_at');
        });
    }
};
