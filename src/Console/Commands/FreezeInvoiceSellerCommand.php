<?php

declare(strict_types=1);

namespace Pushery\Billing\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Pushery\Billing\Contracts\SellerPartyResolver;
use Pushery\Billing\Models\InvoiceRecord;
use Pushery\Billing\Support\RecordsFile;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Writes the seller onto every invoice, correction and receipt that names none.
 *
 * ## Why such documents exist
 *
 * A document written before the package froze a seller, or while the application's resolver could not name one,
 * asks the resolver on every rendering. It then names whoever sells now, so a move or a rename changes it after the
 * fact. This command writes what the resolver answers today onto it, once, before something changes. A stored seller
 * without a name counts as none, except on a settlement ({@see InvoiceRecord::namesASeller()}). Where the answer of
 * the resolver has no name either, nothing is written, the run names what to set, and it fails.
 *
 * ## After a change that has already happened
 *
 * The package never knew the old details. Give the run the old ones, in `billing.company` or wherever the
 * application's own resolver reads them, and limit it with `--before` to the documents issued before the change.
 *
 * Nothing runs it on its own, and no update does. A second run writes nothing further: a document that names a seller
 * is never changed.
 */
#[AsCommand(name: 'billing:invoices:freeze-seller')]
final class FreezeInvoiceSellerCommand extends Command
{
    protected $signature = 'billing:invoices:freeze-seller
        {--before= : Only documents issued before this day, as YYYY-MM-DD}
        {--dry-run : Count the documents a run would write, and change nothing}';

    protected $description = 'Write the seller onto every invoice, correction and receipt that names none';

    public function handle(SellerPartyResolver $sellers): int
    {
        $before = $this->option('before');

        if ($before !== null && ! RecordsFile::day($before) instanceof CarbonImmutable) {
            $this->components->error('--before takes a day as YYYY-MM-DD.');

            return self::INVALID;
        }

        $documents = InvoiceRecord::model()::query();

        if (is_string($before)) {
            // Midnight at the start of the day in the application's timezone, bound in UTC as the column holds it.
            $documents->where('issued_at', '<', CarbonImmutable::parse($before)->utc());
        }

        $dryRun = $this->option('dry-run') === true;
        $written = 0;
        $unnamed = 0;
        $failed = 0;

        // Every document is read and asked whether it names a seller, rather than selected by a condition of its own
        // that could come to disagree with that answer.
        $documents->chunkById(100, function (Collection $page) use ($sellers, $dryRun, &$written, &$unnamed, &$failed): void {
            /** @var Collection<int, InvoiceRecord> $page */
            foreach ($page as $document) {
                if ($document->namesASeller($document->seller)) {
                    continue;
                }

                try {
                    $seller = $sellers->sellerFor($document)->toArray();

                    if (! InvoiceRecord::isNamedParty($seller)) {
                        $unnamed++;

                        continue;
                    }

                    // A dry run asks the resolver as well, so it counts what a run would write.
                    if (! $dryRun) {
                        $document->seller = $seller;
                        $document->save();
                    }

                    $written++;
                } catch (Throwable $refused) {
                    $failed++;
                    $this->components->error(OutputFormatter::escape($this->nameOf($document).': '.$refused->getMessage()));
                }
            }
        });

        $this->components->info(OutputFormatter::escape(($dryRun ? 'Would write' : 'Wrote')." the seller onto {$written} document(s)."));

        $left = $dryRun ? 'would be left' : 'were left';

        if ($unnamed > 0) {
            $this->components->warn(OutputFormatter::escape("{$unnamed} document(s) {$left} without a seller, because SellerPartyResolver answers for them without a name. Set billing.company.name, or bind a SellerPartyResolver of your own that names the seller, and run the command again."));
        }

        if ($failed > 0) {
            $this->components->warn(OutputFormatter::escape("{$failed} document(s) {$left} without one, named above. Fix the cause and run the command again."));
        }

        return $unnamed + $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** The document by its number, or by its id where it has none. */
    private function nameOf(InvoiceRecord $document): string
    {
        $key = $document->getKey();

        return $document->number ?? 'document '.(is_scalar($key) ? (string) $key : '');
    }
}
