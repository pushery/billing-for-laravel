<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The path of the PDF an invoice was issued as, so that a download can serve that file rather than a render of today.
 *
 * The package keeps no PDF on its own. An empty value means that none was kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->string('pdf_path')->nullable()->after('number');
        });
    }

    public function down(): void
    {
        Schema::table('billing_invoices', function (Blueprint $table): void {
            $table->dropColumn('pdf_path');
        });
    }
};
