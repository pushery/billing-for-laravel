<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pushery\Billing\Support\MigrationLocks;

/**
 * Where a kept PDF is, and what it has to be.
 *
 * `pdf_path` alone was read on whatever disk `billing.invoices.pdf_disk` named at the moment of reading, so moving
 * that setting looked for older files in the new place, and a changed file was handed out like the real one. The
 * disk and the SHA-256 are written when the package keeps a PDF. A row without them reads the configured disk and
 * is compared with nothing, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->string('pdf_disk')->nullable()->after('pdf_path');
            $table->char('pdf_sha256', 64)->nullable()->after('pdf_disk');
        });
    }

    public function down(): void
    {
        MigrationLocks::bound();

        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->dropColumn(['pdf_disk', 'pdf_sha256']);
        });
    }
};
