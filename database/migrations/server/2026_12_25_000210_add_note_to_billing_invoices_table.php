<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Billing\Support\MigrationLocks;

/**
 * The note of the application on a document.
 *
 * Written when the document is created, in the language of the document, and frozen with the amounts, so a later
 * change of the text reaches no document that was already issued. A row from before this column carries none.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->text('note')->nullable()->after('locale');
        });
    }

    public function down(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->dropColumn('note');
        });
    }
};
