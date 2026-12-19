<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Billing\Support\BillingSchema;

/**
 * A referral the application rewards and names by its own key, because no row of this package stands for it. A credit
 * movement names its cause by an integer key, so the referral gets a row here. `reference` is the key as the
 * application gave it, and `fingerprint`, its SHA-256, holds the unique index: it compares a key exactly on every
 * engine, where MySQL's default collation would take two keys that differ only in case for one. Server-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_referrals', function (Blueprint $table): void {
            $table->id();
            $table->char('fingerprint', 64);
            $table->string('reference');
            // With their zone on PostgreSQL and as a DATETIME on MySQL, like every moment of the package's tables.
            $table->dateTimeTz('created_at')->nullable();
            $table->dateTimeTz('updated_at')->nullable();

            $table->unique('fingerprint', BillingSchema::indexName('billing_referrals_fingerprint_unique'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_referrals');
    }
};
