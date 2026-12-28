<?php

declare(strict_types=1);

namespace Pushery\Billing\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The files a retained record keeps on a disk, removed after the record when its window has run out.
 *
 * Three tables hold rows whose document also lives as a file: an invoice's kept PDF under `pdf_path`, on the disk its
 * `pdf_disk` names or else `billing.invoices.pdf_disk`, and a produced tax return, recapitulative statement or
 * seller-reporting file under `written_to`, which names its disk and path as `disk:path`. The file carries the same
 * personal data as the row, so deleting the row alone ends the record and leaves the document on the disk with no end.
 *
 * A file goes after its row, never before, so a row a hold keeps between selection and deletion still finds its
 * file. And it goes only when no remaining row names it: a return produced again for the same period writes to the
 * same path, so an older row and a newer one can name one file, and the older row's window is not the newer one's.
 * A file is a disk and a path together: one path on two disks is two files.
 *
 * A file that is already gone is counted, not an error. A file the disk does not remove is logged with its disk and
 * path, counted as failed, and kept in `billing_stranded_files`: its row is gone, and that list is what the next run
 * works through before it prunes, until the disk removes the file.
 */
final class StoredDocumentFiles
{
    /** The files a run could not remove, which the next run tries again. */
    private const string STRANDED = 'billing_stranded_files';

    /** table => the column that names the stored file of a row */
    private const array COLUMNS = [
        'billing_invoices' => 'pdf_path',
        'billing_tax_return_exports' => 'written_to',
        'billing_reporting_exports' => 'written_to',
    ];

    private int $removed = 0;

    private int $missing = 0;

    private int $failed = 0;

    private int $pending = 0;

    public function __construct(
        private readonly Repository $config,
        private readonly FilesystemFactory $filesystems,
    ) {}

    /**
     * Delete the rows a query selects, then the files they named that no remaining row names.
     *
     * @return int the rows deleted
     */
    public function deleteWithFiles(string $table, Builder $rows): int
    {
        [$ids, $files] = $this->filesNamedBy($table, clone $rows);

        $deleted = $rows->delete();

        foreach ($this->unshared($table, $ids, $files) as [$disk, $path]) {
            $this->remove($disk, $path);
        }

        return $deleted;
    }

    /**
     * Count the rows a query selects, and the files that would go with them, without removing anything.
     *
     * @return int the rows selected
     */
    public function countWithFiles(string $table, Builder $rows): int
    {
        [$ids, $files] = $this->filesNamedBy($table, clone $rows);

        $this->pending += count($this->unshared($table, $ids, $files));

        return $rows->count();
    }

    /**
     * Try again to remove each file an earlier run could not.
     *
     * A file a row names again keeps its place on the disk and loses only its entry: a return produced again for the
     * same period writes to the same path. A file already gone counts as missing and one removed as removed, and both
     * end their entry. A file the disk still does not remove keeps its entry and counts as failed, logged as before.
     */
    public function retryStranded(): void
    {
        if (! TableLookup::exists(self::STRANDED, BillingConnection::name())) {
            return;
        }

        $connection = BillingConnection::connection();

        foreach ($connection->table(self::STRANDED)->orderBy('id')->get(['id', 'disk', 'path']) as $entry) {
            $disk = is_string($entry->disk ?? null) ? $entry->disk : '';
            $path = is_string($entry->path ?? null) ? $entry->path : '';
            $failedBefore = $this->failed;

            if (! $this->namedByARow($disk, $path)) {
                $this->remove($disk, $path, strand: false);
            }

            if ($this->failed === $failedBefore) {
                $connection->table(self::STRANDED)->where('id', $entry->id)->delete();
            }
        }
    }

    /** Count the files an earlier run could not remove, which a real run tries again, as pending. */
    public function countStranded(): void
    {
        if (TableLookup::exists(self::STRANDED, BillingConnection::name())) {
            $this->pending += BillingConnection::connection()->table(self::STRANDED)->count();
        }
    }

    /** Files removed so far. */
    public function removed(): int
    {
        return $this->removed;
    }

    /** Files a pruned row named that were no longer on their disk. */
    public function missing(): int
    {
        return $this->missing;
    }

    /** Files the disk did not remove, each logged with its disk and path. */
    public function failed(): int
    {
        return $this->failed;
    }

    /** Files a dry run found that a real run would remove. */
    public function pending(): int
    {
        return $this->pending;
    }

    /**
     * The ids of the selected rows that name a file, and the files they name, keyed by disk and path.
     *
     * @return array{list<mixed>, array<string, array{string, string}>}
     */
    private function filesNamedBy(string $table, Builder $rows): array
    {
        $column = self::COLUMNS[$table] ?? null;

        if ($column === null) {
            return [[], []];
        }

        $ids = [];
        $files = [];

        $columns = $table === 'billing_invoices' ? ['id', $column, 'pdf_disk'] : ['id', $column];

        foreach ($rows->whereNotNull($column)->get($columns) as $row) {
            $value = $row->{$column} ?? null;
            $ownDisk = $row->pdf_disk ?? null;
            $located = is_string($value) ? $this->locate($table, $value, is_string($ownDisk) ? $ownDisk : null) : null;

            if ($located === null) {
                continue;
            }

            $ids[] = $row->id;
            // Two invoices can name one path on two disks, which are two files.
            $files[$located[0]."\0".$located[1]] = $located;
        }

        return [$ids, $files];
    }

    /**
     * Where a stored value points: the disk of the invoice for its PDF, the disk the value itself names otherwise.
     *
     * @return array{string, string}|null
     */
    private function locate(string $table, string $value, ?string $ownDisk): ?array
    {
        if (trim($value) === '') {
            return null;
        }

        if ($table === 'billing_invoices') {
            $disk = $this->invoiceDisk($ownDisk);

            return $disk === null ? null : [$disk, $value];
        }

        $separator = strpos($value, ':');

        if (in_array($separator, [false, 0, strlen($value) - 1], true)) {
            return null;
        }

        return [substr($value, 0, $separator), substr($value, $separator + 1)];
    }

    /** The disk of an invoice's PDF: the one the row names, or the configured one where it names none. */
    private function invoiceDisk(?string $ownDisk): ?string
    {
        if ($ownDisk !== null && trim($ownDisk) !== '') {
            return $ownDisk;
        }

        $disk = $this->config->get('billing.invoices.pdf_disk');

        return is_string($disk) && trim($disk) !== '' ? $disk : null;
    }

    /**
     * The files no row outside the selection names.
     *
     * @param  list<mixed>  $ids
     * @param  array<string, array{string, string}>  $files  disk and path => [disk, path]
     * @return list<array{string, string}>
     */
    private function unshared(string $table, array $ids, array $files): array
    {
        $column = self::COLUMNS[$table] ?? null;

        if ($column === null) {
            return [];
        }

        $unshared = [];

        foreach ($files as [$disk, $path]) {
            if (! $this->namedIn($table, $column, $disk, $path, $ids)) {
                $unshared[] = [$disk, $path];
            }
        }

        return $unshared;
    }

    private function remove(string $diskName, string $path, bool $strand = true): void
    {
        try {
            $disk = $this->filesystems->disk($diskName);

            if (! $disk->exists($path)) {
                $this->missing++;

                return;
            }

            if ($disk->delete($path)) {
                $this->removed++;

                return;
            }

            $reason = 'the disk reported that it did not remove the file';
        } catch (Throwable $e) {
            $reason = $e->getMessage();
        }

        $this->failed++;

        Log::error('billing: the file of a pruned record could not be removed', [
            'disk' => $diskName,
            'path' => $path,
            'reason' => $reason,
        ]);

        if ($strand) {
            $this->strand($diskName, $path);
        }
    }

    /** Keep a file the disk did not remove in the list the next run works through, once however often it failed. */
    private function strand(string $diskName, string $path): void
    {
        if (! TableLookup::exists(self::STRANDED, BillingConnection::name())) {
            return;
        }

        BillingConnection::connection()->table(self::STRANDED)->updateOrInsert(
            ['fingerprint' => hash('sha256', $diskName."\0".$path)],
            ['disk' => $diskName, 'path' => $path, 'failed_at' => Date::now()],
        );
    }

    /**
     * Whether a row of one of the three tables names the file on its disk: an invoice by its path on its own disk or
     * the configured one, an export by `disk:path`.
     */
    private function namedByARow(string $diskName, string $path): bool
    {
        return array_any(
            self::COLUMNS,
            fn (string $column, string $table): bool => $this->namedIn($table, $column, $diskName, $path),
        );
    }

    /**
     * Whether a row of one table outside the given ids names the file.
     *
     * @param  list<mixed>  $except
     */
    private function namedIn(string $table, string $column, string $diskName, string $path, array $except = []): bool
    {
        $rows = BillingConnection::connection()->table($table)->whereNotIn('id', $except);

        if ($table !== 'billing_invoices') {
            return $rows->where($column, $diskName.':'.$path)->exists();
        }

        return $rows->where($column, $path)->get(['pdf_disk'])->contains(function (object $row) use ($diskName): bool {
            $ownDisk = $row->pdf_disk ?? null;

            return $this->invoiceDisk(is_string($ownDisk) ? $ownDisk : null) === $diskName;
        });
    }
}
