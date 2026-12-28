<?php

declare(strict_types=1);

namespace Pushery\Billing\Invoicing;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Pushery\Billing\Models\InvoiceRecord;
use RuntimeException;

/**
 * The PDF an invoice was issued as, where one was kept.
 *
 * `billing_invoices.pdf_path` records where the issued PDF is kept. {@see keep()} stores one and records its disk
 * (`pdf_disk`), its path and its SHA-256 (`pdf_sha256`). An application may also store the file itself and write the
 * path, which is then read on the disk named by `billing.invoices.pdf_disk`. A download serves the kept file before it
 * renders anything. That is not an optimization: everything under a renderer moves over the years an invoice must stay
 * readable — a corrected rate table, an updated address, an improved writer — so a re-render years later resembles the
 * document the recipient holds without being it, and the disagreement surfaces in a dispute, where the other party is
 * the one holding the original. It is the same reasoning `DocumentArtifactStore` applies to the XML forms.
 *
 * None of the three columns is frozen with the document. An application that moves its files changes `pdf_disk` and
 * `pdf_path` together, and the checksum stays as it is, because the bytes are the same.
 *
 * Every download path reads the file here, so the rule holds whichever invoice reader the driver binds.
 */
final readonly class KeptInvoicePdf
{
    /**
     * Keep a PDF as the issued document of an invoice: write it, then record its disk, path and SHA-256.
     *
     * The disk is `$disk`, or `billing.invoices.pdf_disk` where none is given. An invoice keeps one document. The same
     * bytes a second time are no error, so a repeated job runs through: nothing is written while the kept file is where
     * the invoice says, and a file that is gone is written again. A file already at the path is never overwritten.
     *
     * @throws InvalidArgumentException when there is no disk or the path is blank
     * @throws RuntimeException when the invoice already keeps other bytes, another file is at the path, the kept file
     *                          was changed, or the disk does not take the file; the invoice stays as it was
     */
    public function keep(InvoiceRecord $invoice, string $contents, string $path, ?string $disk = null): void
    {
        $disk ??= $this->configuredDisk();

        if ($disk === null || trim($disk) === '') {
            throw new InvalidArgumentException('A PDF is kept on a disk, and none is named: pass $disk or set billing.invoices.pdf_disk.');
        }

        if (trim($path) === '') {
            throw new InvalidArgumentException('A PDF is kept under a path, and the path given is blank.');
        }

        $checksum = hash('sha256', $contents);

        $kept = $invoice->getConnection()->transaction(function () use ($invoice, $contents, $path, $disk, $checksum): InvoiceRecord {
            // Read under a lock, so neither a copy of the invoice loaded earlier nor a job running beside this one
            // keeps a second document over the first.
            $stored = $invoice->newQueryWithoutScopes()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->alreadyKeeps($stored, $contents, $checksum)) {
                $this->write(Storage::disk($disk), $contents, $path, $disk, $stored);
                $stored->forceFill(['pdf_disk' => $disk, 'pdf_path' => $path, 'pdf_sha256' => $checksum])->save();
            }

            return $stored;
        });

        // The caller's instance states what is stored, and saving it later writes none of the three again.
        $invoice->forceFill($kept->only(['pdf_disk', 'pdf_path', 'pdf_sha256']));
        $invoice->syncOriginalAttributes(['pdf_disk', 'pdf_path', 'pdf_sha256']);
    }

    /**
     * The issued PDF as it was kept, or null when there is none to serve.
     *
     * Null covers four different situations on purpose, and only one of them is quiet:
     *
     *  - **No path recorded.** Nobody kept a PDF. Nothing to say — this is the shipped default, and no disk
     *    is touched.
     *  - **A path recorded but no disk, on the invoice or in the configuration.** The application wrote where it
     *    keeps files and never told the package which disk that is. Logged as a warning: the value is being
     *    ignored, and an operator who set one and not the other should learn it from something other than a
     *    support case.
     *  - **A path and a disk recorded, and the file gone.** Logged as an error, because the row promises an
     *    archived document and the archive did not keep it. That is an incident.
     *  - **The file there, and not the one that was kept.** Its SHA-256 differs from the one on the invoice. It is
     *    not handed out, and logged as an error like a lost one.
     *
     * The caller renders where it can in every one of them, deliberately. Refusing would lock an owner out of
     * their own invoice to make a point about an archive they do not control, and the document the package
     * can still produce is worth more to them than a dead link. What must not happen is the substitution
     * going unrecorded — so the divergence is loud in the log and invisible in the response, which is the
     * right way round: the reader gets their invoice, the operator gets the incident.
     */
    public function contents(InvoiceRecord $invoice): ?string
    {
        $path = $this->recorded($invoice->pdf_path);

        if ($path === null) {
            return null;
        }

        $context = ['invoice' => $invoice->number ?? $invoice->id, 'pdf_path' => $path];
        $disk = $this->disk($invoice);

        if ($disk === null) {
            Log::warning('An invoice records a kept PDF, but it names no disk and billing.invoices.pdf_disk is not configured, so the stored file cannot be served. Where a PDF renderer is bound, a fresh render is served instead.', $context);

            return null;
        }

        $filesystem = Storage::disk($disk);

        if (! $filesystem->exists($path)) {
            Log::error('An invoice records a kept PDF that is not on its disk. Where a PDF renderer is bound, the document served is a fresh render and may differ from the one its recipient holds.', [...$context, 'disk' => $disk]);

            return null;
        }

        $contents = $filesystem->get($path);
        $checksum = $this->recorded($invoice->pdf_sha256);

        if ($checksum !== null && ($contents === null || hash('sha256', $contents) !== $checksum)) {
            Log::error('An invoice records a kept PDF whose file does not match its SHA-256, so it is not served. Where a PDF renderer is bound, the document served is a fresh render and may differ from the one its recipient holds.', [...$context, 'disk' => $disk]);

            return null;
        }

        return $contents;
    }

    /**
     * Whether the invoice names a kept file on a disk, answered without touching the disk, so a list of invoices
     * can offer the download without asking storage once per row. A file that turns out to be gone or changed is
     * reported when it is asked for.
     */
    public function isRecorded(InvoiceRecord $invoice): bool
    {
        return $this->recorded($invoice->pdf_path) !== null && $this->disk($invoice) !== null;
    }

    /**
     * Whether the invoice already keeps these bytes where it says it does. False where nothing was kept yet or the
     * kept file is gone, so it is written.
     */
    private function alreadyKeeps(InvoiceRecord $invoice, string $contents, string $checksum): bool
    {
        $recorded = $this->recorded($invoice->pdf_sha256);

        if ($recorded === null) {
            return false;
        }

        $number = $invoice->number ?? $invoice->id;

        if ($recorded !== $checksum) {
            throw new RuntimeException("Invoice {$number} already keeps a PDF with other contents, and an issued document is kept once.");
        }

        $disk = $this->disk($invoice);
        $path = $this->recorded($invoice->pdf_path);

        if ($disk === null || $path === null || ! Storage::disk($disk)->exists($path)) {
            return false;
        }

        if (Storage::disk($disk)->get($path) !== $contents) {
            throw new RuntimeException("The kept PDF of invoice {$number} at {$path} on the disk {$disk} was changed. Remove the file before keeping the PDF again.");
        }

        return true;
    }

    /** Write the file where nothing else is, so no other document is overwritten. */
    private function write(Filesystem $filesystem, string $contents, string $path, string $disk, InvoiceRecord $invoice): void
    {
        $number = $invoice->number ?? $invoice->id;

        if ($filesystem->exists($path)) {
            // The same bytes are there already, from a run that wrote the file and never recorded it.
            if ($filesystem->get($path) !== $contents) {
                throw new RuntimeException("Another file is already at {$path} on the disk {$disk}, so the PDF of invoice {$number} was not written over it.");
            }

            return;
        }

        if (! $filesystem->put($path, $contents)) {
            throw new RuntimeException("The disk {$disk} did not take the PDF of invoice {$number} at {$path}.");
        }
    }

    /** The disk the kept file is on: the invoice's own, or the configured one where it names none. */
    private function disk(InvoiceRecord $invoice): ?string
    {
        return $this->recorded($invoice->pdf_disk) ?? $this->configuredDisk();
    }

    private function configuredDisk(): ?string
    {
        $disk = Config::get('billing.invoices.pdf_disk');

        return is_string($disk) ? $this->recorded($disk) : null;
    }

    /** A recorded value, where there is one. Whitespace is not a location. */
    private function recorded(?string $value): ?string
    {
        return $value !== null && trim($value) !== '' ? $value : null;
    }
}
