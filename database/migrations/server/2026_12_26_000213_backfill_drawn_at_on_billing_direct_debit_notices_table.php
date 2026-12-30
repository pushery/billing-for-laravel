<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pushery\SQLens\Attributes\SqlensIgnore;

/**
 * Counts the notices of one order's charge whose day had passed before the upgrade as drawn.
 *
 * Whether such a debit was drawn is recorded nowhere, so a charge that is still open is announced again rather than
 * drawn without a notice. The day of the notice stands in for the moment. A notice whose day is today or later stays
 * unused, and so does every notice of a subscription's cycles, which names no order. Only an empty column is filled, so a
 * second run changes nothing.
 */
return new
#[SqlensIgnore(['GEN.L4.DOWN_MISSING'], reason: 'The filled values live in the column that the rollback of the migration before this one drops, so there is nothing to restore.')]
class extends Migration
{
    public function up(): void
    {
        // PostgreSQL reads a moment without an offset in the time zone of the session, so it is written with one there.
        $format = Schema::getConnection()->getDriverName() === 'pgsql' ? 'Y-m-d H:i:sP' : 'Y-m-d H:i:s';

        DB::table('billing_direct_debit_notices')
            ->whereNotNull('order_id')
            ->whereNull('drawn_at')
            ->where('debit_on', '<', Carbon::now('UTC')->toDateString())
            ->select(['id', 'debit_on'])
            ->chunkById(500, function (Collection $rows) use ($format): void {
                foreach ($rows->groupBy('debit_on') as $day => $notices) {
                    DB::table('billing_direct_debit_notices')
                        ->whereIn('id', $notices->pluck('id')->all())
                        ->update(['drawn_at' => Carbon::parse((string) $day, 'UTC')->startOfDay()->format($format)]);
                }
            });
    }

    /** Deliberately nothing: rolling back the migration before this one drops the column with what it was filled with. */
    public function down(): void {}
};
