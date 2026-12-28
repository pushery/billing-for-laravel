<?php

declare(strict_types=1);

namespace Pushery\Billing\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Traits\Localizable;
use Override;
use Pushery\Billing\Casts\UtcDateTime;
use Pushery\Billing\Contracts\InvoiceNote;
use Pushery\Billing\Contracts\SellerPartyResolver;
use Pushery\Billing\Enums\DeemedSupplyOfGoods;
use Pushery\Billing\Enums\DocumentSeries;
use Pushery\Billing\Enums\FanReceiptTier;
use Pushery\Billing\Enums\InvoiceCorrectionKind;
use Pushery\Billing\Enums\InvoiceStatus;
use Pushery\Billing\Enums\PlaceOfSupplyRule;
use Pushery\Billing\Enums\RecipientTaxStatus;
use Pushery\Billing\Enums\ReversalAttribution;
use Pushery\Billing\Enums\RoundingResidual;
use Pushery\Billing\Enums\SellerOfRecordPosture;
use Pushery\Billing\Enums\SettlementDocumentType;
use Pushery\Billing\Enums\SupplyRegime;
use Pushery\Billing\Enums\TaxArchetype;
use Pushery\Billing\Enums\TaxationBasis;
use Pushery\Billing\Enums\TaxBaseChangeReason;
use Pushery\Billing\Enums\TaxExemptionReason;
use Pushery\Billing\Enums\TaxRateCategory;
use Pushery\Billing\Events\InvoiceIssued;
use Pushery\Billing\Invoicing\Guards\ChargeClaimKeyDeriver;
use Pushery\Billing\Invoicing\Guards\ImmutableIssuedInvoiceGuard;
use Pushery\Billing\Invoicing\Guards\MarginStatesNoTaxGuard;
use Pushery\Billing\Invoicing\Guards\RegimePostureGuard;
use Pushery\Billing\Invoicing\Guards\SellerMatchesPostureGuard;
use Pushery\Billing\Invoicing\Guards\TaxWithoutBasisGuard;
use Pushery\Billing\Marketplace\DocumentRoleGuard;
use Pushery\Billing\Models\Concerns\Replaceable;
use Pushery\Billing\Models\Concerns\StoresMomentsWithTheirOffset;
use Pushery\Billing\Support\LineDescriptions;
use Pushery\Billing\Tax\UnionMembership;
use Pushery\Billing\ValueObjects\CountingPeriod;
use Pushery\Billing\ValueObjects\Invoice;
use Pushery\Billing\ValueObjects\Money;
use Throwable;
use UnexpectedValueException;

/**
 * A stored invoice. Maps to the neutral {@see Invoice} DTO the Invoices contract returns, so views
 * never touch the model or a provider object.
 *
 * @property int $id
 * @property ?string $owner_type
 * @property int|string|null $owner_id
 * @property ?string $erased_owner_key
 * @property ?string $provider
 * @property ?string $provider_id
 * @property ?int $order_id
 * @property ?string $number
 * @property ?string $pdf_path where the issued PDF is kept, on `pdf_disk`. Not frozen: an application that moves its files
 *                             changes it together with `pdf_disk`
 * @property ?string $pdf_disk the disk of `pdf_path`; null reads `billing.invoices.pdf_disk`
 * @property ?string $pdf_sha256 the SHA-256 of the kept PDF, which a served file has to match; it stays as it is when the
 *                               file moves
 * @property ?int $credited_invoice_id
 * @property ?string $credited_invoice_number
 * @property ?int $reissue_of_invoice_id
 * @property ?int $restates_invoice_id the settlement this one was issued in place of, after that one was canceled
 * @property ?int $reinstates_invoice_id the invoice whose credit this one charges again, after a chargeback was reversed
 * @property int $total_minor
 * @property string $currency
 * @property ?string $locale
 * @property ?string $note the application's note on the document, in its language; null where it has none
 * @property InvoiceStatus $status
 * @property ?Carbon $issued_at
 * @property ?Carbon $due_at
 * @property ?Carbon $created_at
 * @property ?array<string,mixed> $buyer
 * @property ?array<string,mixed> $seller
 * @property ?int $subtotal_minor
 * @property ?int $tax_minor
 * @property bool $reverse_charge
 * @property bool $tax_exempt
 * @property ?TaxExemptionReason $tax_exemption_reason
 * @property ?string $buyer_reference
 * @property ?string $vat_note
 * @property bool $oss
 * @property bool $ioss whether the import scheme's return declares the sale
 * @property ?DeemedSupplyOfGoods $deemed_supply the paragraph that makes the platform the supplier of the goods,
 *                                               on both documents of such a sale and on their corrections
 * @property ?string $goods_located_in where goods already in the Union were when the transport began, as an
 *                                     ISO 3166 code, on a document of a deemed supply of such goods
 * @property ?string $destination_country
 * @property ?string $destination_subdivision the subdivision of that country, where the obligation is a
 *                                            subdivision's rather than the country's — `CA`, `NY`, `BY`.
 *                                            Null means none was settled, which is an answer and not a gap
 * @property ?string $oss_rate
 * @property ?TaxArchetype $tax_archetype
 * @property ?TaxArchetype $sold_alongside_archetype
 * @property ?PlaceOfSupplyRule $place_of_supply_rule
 * @property ?TaxRateCategory $tax_rate_category
 * @property ?int $tax_rate_bps
 * @property ?int $supply_rate_bps the rate the supply is taxable at, whoever supplies it; set on a settlement even where
 *                                 the document states no tax, and on a document the package bills itself as the
 *                                 statutory rate it was taxed at; null on every other document
 * @property ?bool $platform_reporting
 * @property ?string $rate_matrix_version
 * @property ?RecipientTaxStatus $recipient_tax_status
 * @property ?TaxationBasis $taxation_basis
 * @property ?int $margin_minor
 * @property ?SupplyRegime $supply_regime
 * @property ?SellerOfRecordPosture $seller_posture
 * @property ?InvoiceCorrectionKind $correction_kind
 * @property ?TaxBaseChangeReason $tax_base_change_reason
 * @property ?string $settled_charge_reference
 * @property ?int $refund_attempt_id the reversal this correcting document documents, when one was recorded
 * @property ?string $correction_key the event this correcting document corrects, where the event has no row of
 *                                   its own; unique together with the corrected document
 * @property ?RefundAttempt $refundAttempt
 * @property ?string $charge_claim_key `provider|reference` for the document that claims a settled charge
 *                                     as the sale's first one; null on a reissue, on every correction and
 *                                     on anything carrying a period, which is what lets a unique index
 *                                     hold the invariant without refusing documents that must exist.
 *                                     Derived when the row is created — never assigned by a caller
 * @property ?int $commission_bps
 * @property ?int $commission_flat_minor
 * @property ?RoundingResidual $commission_residual
 * @property ?SettlementDocumentType $settlement_document_type
 * @property ?DocumentSeries $document_series
 * @property ?FanReceiptTier $receipt_tier
 * @property ?string $settlement_period
 * @property ?Carbon $service_period_start
 * @property ?Carbon $service_period_end
 * @property ?Carbon $delivered_on
 * @property ?Carbon $invoice_effect_revoked_at
 * @property ?Carbon $write_off_recovered_at when a later payment reopened this write-off; null while it stands
 * @property ?string $invoice_effect_revoked_channel
 * @property ?int $fan_gross_minor
 * @property ?array<int,array<string,mixed>> $lines
 */
class InvoiceRecord extends Model
{
    use Localizable {
        withLocale as private;
    }
    use Replaceable;
    use StoresMomentsWithTheirOffset;

    protected $table = 'billing_invoices';

    /** @var list<string> */
    protected $fillable = [
        'owner_type', 'owner_id', 'provider', 'provider_id', 'order_id', 'number', 'pdf_path', 'pdf_disk', 'total_minor', 'currency', 'locale', 'note',
        'status', 'issued_at', 'due_at', 'credited_invoice_id', 'credited_invoice_number', 'reissue_of_invoice_id', 'restates_invoice_id',
        'reinstates_invoice_id', 'refund_attempt_id', 'correction_key',
        'buyer', 'subtotal_minor',
        'tax_minor', 'reverse_charge', 'tax_exempt', 'tax_exemption_reason', 'buyer_reference', 'vat_note', 'oss', 'ioss', 'deemed_supply', 'goods_located_in', 'destination_country', 'destination_subdivision', 'oss_rate',
        'tax_archetype', 'sold_alongside_archetype', 'place_of_supply_rule', 'tax_rate_category', 'tax_rate_bps', 'supply_rate_bps', 'platform_reporting',
        'rate_matrix_version', 'recipient_tax_status', 'taxation_basis', 'margin_minor', 'supply_regime', 'seller_posture', 'seller',
        'settlement_document_type', 'document_series', 'receipt_tier', 'settlement_period',
        'service_period_start', 'service_period_end', 'delivered_on',
        'invoice_effect_revoked_at', 'invoice_effect_revoked_channel', 'write_off_recovered_at', 'fan_gross_minor', 'correction_kind', 'tax_base_change_reason', 'settled_charge_reference',
        'commission_bps', 'commission_flat_minor', 'commission_residual', 'lines',
    ];

    /**
     * The scalar columns an issued document may never change.
     *
     * A constant rather than an inline list because there is a third copy of this knowledge — the test that
     * proves each column is refused — and a third copy that repeats rather than derives is one that rots.
     * It did: `tax_exemption_reason` was missing from the list and from the test at the same time, so the
     * guard against an editable tax characteristic was green while one stayed editable.
     *
     * @var list<string>
     */
    public const array FROZEN_SCALARS = [
        'number', 'total_minor', 'subtotal_minor', 'tax_minor', 'currency', 'reverse_charge', 'tax_exempt',
        // Why it was exempt, frozen beside the fact that it was. The two were split for a while — the
        // flag frozen, the reason editable — and they are not interchangeable: a reverse-charged
        // supply is taxed and an export outside the union is not. Both e-invoice renderers read this
        // column as the EN 16931 exemption reason, so an editable one lets a numbered document claim
        // afterwards that it was an export, with every amount on it still adding up.
        'tax_exemption_reason',
        'buyer_reference', 'vat_note', 'oss', 'ioss', 'destination_country', 'destination_subdivision', 'oss_rate', 'issued_at',
        // Which supply of goods the platform is treated as making, and where the goods set out from. Both documents of
        // such a sale are written from one classification, and a document that could be moved to the other paragraph
        // afterwards would be declared in a return it no longer belongs to.
        'deemed_supply', 'goods_located_in',
        // The tax characteristics of the sale, frozen for the same reason as the amounts: they were
        // read back from the product until now, and a product can be reclassified after it has been
        // sold. A correction that re-derived them would reverse an amount nobody ever declared, and
        // report it into a country the original sale never touched — without looking wrong.
        // …and what a voluntary payment was paid on, for the same reason one step removed: it is the
        // input every one of those characteristics was derived from, so an amendable reference would
        // let a settled tip be re-pointed at a different product and silently change whether the
        // seller behind it has to be reported at all.
        'tax_archetype', 'sold_alongside_archetype', 'place_of_supply_rule', 'tax_rate_category', 'tax_rate_bps',
        'supply_rate_bps', 'platform_reporting', 'rate_matrix_version', 'recipient_tax_status', 'taxation_basis', 'margin_minor',
        // The shape of the sale and who it named as seller. Re-classifying a settled transaction
        // does not adjust a number: it makes every document already issued about it describe a
        // transaction that did not happen. The only correct path is to cancel and re-issue.
        'supply_regime', 'seller_posture', 'settlement_document_type', 'document_series', 'receipt_tier', 'settlement_period',
        // Which months the document is for. Frozen with the amounts, because it is the same kind of
        // claim: moving a period on an issued document silently re-declares the supply into another
        // return, and the totals stay perfectly consistent while doing it. Cancel and re-issue.
        'service_period_start', 'service_period_end', 'delivered_on',
        // …and whose reference that is. The two are one key, and freezing half of it froze nothing:
        // an update could re-point a numbered tax document at another payment provider while the
        // reference it belongs to stayed put.
        'provider',
        'fan_gross_minor', 'correction_kind', 'tax_base_change_reason', 'settled_charge_reference',
        // The claim on that reference. It is derived at creation and it is what a unique index reads,
        // so an update that cleared it would hand the sale's exclusive slot back and let a second
        // first-document be written for a charge that already has one — undoing the constraint from
        // inside the application, which is the one direction a database cannot defend itself in.
        'charge_claim_key',
        // Which cycle raised this document. Same class as the claim key, and it holds the same unique
        // index: a locally raised invoice carries the order it was raised from, and that pairing is what
        // makes a redelivered cycle return the document it already wrote instead of drawing a second
        // number. An editable link would hand that slot back — and, worse, re-point a numbered tax
        // document at a different sale while every amount on it still added up.
        'order_id',
        // Which reversal this document documents. A correction that could be re-pointed at a different
        // attempt would restate what a past document was about, and the join exists precisely so a reader
        // can trust that pairing — an editable link answers a different question every time it is read.
        'refund_attempt_id',
        // Which event a correction corrects, where no reversal row names it. It holds a unique index with the
        // corrected document, so an update that cleared it would hand the event's slot back and let a second
        // correction be written for it.
        'correction_key',
        // Which settlement this one was issued in place of. It decided at creation that this document
        // claims no charge of its own, and a link that could be moved afterwards would re-point a numbered
        // document at a supply it never replaced.
        'restates_invoice_id',
        // Which invoice this one charges again. It decides what that invoice stands credited at, so a link that could be
        // moved afterwards would hand a credited amount back to one invoice and take it from another.
        'reinstates_invoice_id',
        'commission_bps', 'commission_flat_minor', 'commission_residual',
        // The language the document is written in. The readable document renders in it, so a document whose
        // language could change would read differently to everybody who had already been given it.
        'locale',
        // The application's note on the document, frozen as it was worded when the document was issued.
        'note',
    ];

    /**
     * The columns that say how a supply was taxed, which every correction of it shares.
     *
     * A correction reduces a supply that was taxed one way, and it is taxed the same way: the same rate and
     * category, the same country, the same exemption and the same party accounting for the tax. Deciding any
     * of that again for the correction would be a second opinion about a question settled when the original
     * was issued. Two correction writers did exactly that by omission: they carried the rate and the
     * one-stop-shop fields and left the rest behind, so a credit note against a reverse-charged sale to a
     * business in another member state read as a domestic sale in the booking export, the e-invoice and the
     * recapitulative statement.
     *
     * All of them are frozen on the document as well; a column that could change after issue could not be
     * shared with a correction issued later.
     *
     * @var list<string>
     */
    public const array TAX_POSITION = [
        'reverse_charge', 'tax_exempt', 'tax_exemption_reason', 'oss', 'ioss', 'deemed_supply', 'goods_located_in', 'destination_country', 'destination_subdivision',
        'oss_rate', 'tax_archetype', 'sold_alongside_archetype', 'place_of_supply_rule', 'tax_rate_category', 'tax_rate_bps',
        'supply_rate_bps', 'platform_reporting', 'rate_matrix_version', 'recipient_tax_status', 'taxation_basis',
        'supply_regime', 'seller_posture',
    ];

    /**
     * The same defaults the schema carries, so a row that was just created reads like one that was read back.
     *
     * Without them a model created without these columns holds null for each, while the row the database
     * stores holds the value — a disagreement that lasts only until somebody re-reads, which is exactly why
     * it hides.
     *
     * @var array<string, bool|string>
     */
    protected $attributes = [
        'status' => 'draft',
        'reverse_charge' => false,
        'tax_exempt' => false,
        'oss' => false,
        'ioss' => false,
    ];

    /** @var array<string,string> */
    protected $casts = [
        'total_minor' => 'integer',
        'subtotal_minor' => 'integer',
        'tax_minor' => 'integer',
        'fan_gross_minor' => 'integer',
        'reverse_charge' => 'boolean',
        'tax_exemption_reason' => TaxExemptionReason::class,
        'tax_exempt' => 'boolean',
        'oss' => 'boolean',
        'ioss' => 'boolean',
        'deemed_supply' => DeemedSupplyOfGoods::class,
        // decimal:2 keeps the applied VAT rate exact (a string, e.g. "19.00") — a float cast would let
        // 19.00 drift, and the rate on a frozen tax document must round-trip byte-for-byte.
        'oss_rate' => 'decimal:2',
        'status' => InvoiceStatus::class,
        // Not the plain 'datetime' cast: this package targets a non-UTC (German) app, and the framework
        // default re-reads a stored instant in the app timezone, shifting an invoice's frozen issue instant
        // by the UTC offset on every round-trip. UtcDateTime keeps the instant exact — same as the
        // Subscription model does for its provider timestamps.
        'issued_at' => UtcDateTime::class,
        'due_at' => UtcDateTime::class,
        'tax_archetype' => TaxArchetype::class,
        'sold_alongside_archetype' => TaxArchetype::class,
        'place_of_supply_rule' => PlaceOfSupplyRule::class,
        'tax_rate_category' => TaxRateCategory::class,
        'tax_rate_bps' => 'integer',
        'supply_rate_bps' => 'integer',
        'commission_bps' => 'integer',
        'commission_flat_minor' => 'integer',
        'platform_reporting' => 'boolean',
        'recipient_tax_status' => RecipientTaxStatus::class,
        'taxation_basis' => TaxationBasis::class,
        'margin_minor' => 'integer',
        'supply_regime' => SupplyRegime::class,
        'seller_posture' => SellerOfRecordPosture::class,
        'settlement_document_type' => SettlementDocumentType::class,
        'document_series' => DocumentSeries::class,
        'correction_kind' => InvoiceCorrectionKind::class,
        'commission_residual' => RoundingResidual::class,
        'receipt_tier' => FanReceiptTier::class,
        'tax_base_change_reason' => TaxBaseChangeReason::class,
        'invoice_effect_revoked_at' => UtcDateTime::class,
        'write_off_recovered_at' => UtcDateTime::class,
        'buyer' => 'array',
        'seller' => 'array',
        'lines' => 'array',
        // Whole days, never instants: a service period is stated in days on every document format that
        // carries it, and a time of day would make two documents for the same month differ by when they
        // happened to be issued.
        'service_period_start' => 'date',
        'service_period_end' => 'date',
        'delivered_on' => 'date',
    ];

    /**
     * What this document was converted at, one row per conversion layer.
     *
     * The direction that matters: a correction asks what the document was booked at, and reads these rows
     * rather than converting again. Re-deriving would reverse an amount nobody ever declared, and the
     * difference would be a currency movement rather than anything either party did.
     *
     * Empty on a single-currency sale, which never converted and has nothing to freeze.
     *
     * @return HasMany<InvoiceExchangeRate, $this>
     */
    public function exchangeRates(): HasMany
    {
        return $this->hasMany(InvoiceExchangeRate::model(), 'invoice_id');
    }

    /**
     * The reversal this correcting document documents, when one was recorded.
     *
     * Null on an ordinary document, which never documents a reversal, and null on the two correcting paths
     * that hold no attempt — a prepaid term cancellation opens none, and the chargeback effect corrects the
     * chain in a different unit of work from the one that reverses the merchant's share. Null therefore
     * says "no reversal row stands behind this", never "the reversal moved nothing".
     *
     * @return BelongsTo<RefundAttempt, $this>
     */
    public function refundAttempt(): BelongsTo
    {
        return $this->belongsTo(RefundAttempt::model(), 'refund_attempt_id');
    }

    /**
     * GoBD immutability: an issued invoice's content must not change once recorded. The status (the payment
     * state — open → paid → …) may still transition, and the buyer / credited-invoice links are allowed to
     * reconcile (a credit note persisted before its original is stored later backfills the original's frozen
     * buyer and local id). But the number, the amounts, the currency, the tax treatment, the issue date and
     * the line items are frozen: any code path that dirties one of them on an existing row is rejected.
     */
    #[Override]
    protected static function booted(): void
    {
        // Seven delegations, and that shape is the point. A rule written here as a closure could only be
        // exercised by saving a real row against a real database. A rule that expensive to reach is a rule
        // whose edge cases do not get written, and the ungiven edge cases are the ones that come back as
        // defects.
        //
        // Registered here rather than in an observer so no second caller — a job, a console command,
        // consumer code writing its own document — can route around them. What moved is where the rules
        // live, not where they are enforced.

        // The regime and the posture are one decision seen twice, checked at creation because that is the
        // only moment either can be wrong: both columns are frozen afterwards.
        self::creating(static function (self $invoice): void {
            $regime = $invoice->supply_regime;
            $posture = $invoice->seller_posture;

            if ($regime instanceof SupplyRegime && $posture instanceof SellerOfRecordPosture) {
                new RegimePostureGuard()->assertCoherent($regime, $posture);
            }
        });

        // Which document holds the exclusive claim on a settled charge. Assigned rather than defaulted: any
        // value a caller passed is overwritten, because a column deciding whether a duplicate is possible
        // must not be settable.
        self::creating(static function (self $invoice): void {
            $invoice->setAttribute('charge_claim_key', new ChargeClaimKeyDeriver()->keyFor(
                $invoice->settled_charge_reference,
                $invoice->provider,
                coversAPeriod: $invoice->settlement_period !== null,
                isReissue: $invoice->reissue_of_invoice_id !== null,
                isCorrection: $invoice->credited_invoice_id !== null,
                isReplacement: $invoice->restates_invoice_id !== null,
            ));
        });

        // The seller a document names against the posture it carries. Skipped where no seller was
        // snapshotted, so a single-seller row is untouched, and where the document states the seller and the
        // posture of the one it refers to: that pair was judged when that document was written, under the
        // name the platform had then, which may have changed since.
        self::creating(static function (self $invoice): void {
            $posture = $invoice->seller_posture;
            $seller = $invoice->getAttribute('seller');
            $company = Config::get('billing.company');

            if ($posture instanceof SellerOfRecordPosture && is_array($seller) && ! self::repeatsTheSellerItRefersTo($invoice, $posture, $seller)) {
                new SellerMatchesPostureGuard()->assertMatches($posture, $seller, is_array($company) ? $company : []);
            }
        });

        // The document's role against the sale's regime. Keyed on the regime rather than the posture: a
        // self-billed invoice names the creator as seller, which reads as "not the platform", so the posture
        // is not a clean key for a creator-facing document's role.
        self::creating(static function (self $invoice): void {
            $regime = $invoice->supply_regime;
            $series = $invoice->document_series;

            if ($regime instanceof SupplyRegime && $series instanceof DocumentSeries) {
                new DocumentRoleGuard()->assertPermitted($regime, $series);
            }

            // And that a tax figure has something behind it. Checked on CREATE rather than in the issuers,
            // because there are seven of them and the next one is written by somebody who has not read this
            // paragraph — the table is the one place every document must pass through.
            new TaxWithoutBasisGuard()->assertHasBasis($invoice);

            // And that a margin-taxed document states no tax. On create for the same reason: the package
            // issues no such document itself, so every one comes from consumer code, and a stated tax on a
            // frozen row can only be canceled, never corrected.
            new MarginStatesNoTaxGuard()->assertStatesNoTax($invoice);
        });

        // The language the document is written in, decided once, when it is created: its owner's preferred language
        // where the owner names one, the application's otherwise. A caller that knows better passes its own.
        self::creating(static function (self $invoice): void {
            $invoice->forceFill(['locale' => $invoice->locale ?? self::languageOfANewDocument($invoice)]);
        });

        // The seller the document names, frozen as it is written, where the caller names none. Read from the
        // resolver on every rendering instead, a document would name whoever sells then, and every issued one
        // would move with the company. Registered after the guard of the posture, so its verdict stays as it
        // was: it judges the sellers callers state. After every guard, so the application is asked about a
        // document that passed them, although it has no id yet.
        self::creating(static function (self $invoice): void {
            if (! $invoice->namesASeller($invoice->getAttribute('seller'))) {
                self::freezeCurrentSeller($invoice);
            }
        });

        // The application's note on a document the package issues, asked for once. After the language, which it is
        // worded in, and after the seller, so the application reads a document that is otherwise complete.
        self::creating(static function (self $invoice): void {
            if (($invoice->note ?? '') === '' && $invoice->locallyGenerated()) {
                self::freezeCurrentNote($invoice);
            }
        });

        // And what an issued document may no longer change.
        self::updating(static function (self $invoice): void {
            new ImmutableIssuedInvoiceGuard()->assertUnchanged($invoice);
        });

        // Every document the package issues is announced, whoever writes it, an application's own write through the
        // model included. A document mirrored from a provider carries the provider's id and is announced by the
        // provider's event instead.
        self::created(static function (self $invoice): void {
            if ($invoice->locallyGenerated()) {
                self::announceIssued($invoice);
            }
        });
    }

    public function total(): Money
    {
        return Money::of($this->total_minor, $this->currency);
    }

    /**
     * Whether this document was produced here rather than hydrated from a provider's invoice.
     *
     * Derived on purpose, and the absence of a column is the design. `provider_id` is written by exactly
     * two writers, both webhook effects mirroring a provider's own invoice ({@see PersistInvoice},
     * {@see PersistInvoiceCorrection}); the four issuers that produce a document here never set it. So
     * "locally generated" is not a second fact about a row — it is `provider_id === null`, and a stored
     * boolean would be a copy that can disagree with the thing it copies. This package has paid for that
     * shape twice already, and both times the copy was the one that answered.
     *
     * The equivalence is structural rather than lucky, and it holds for both families of writer: a document
     * produced here never carries a provider's id.
     */
    public function locallyGenerated(): bool
    {
        return $this->provider_id === null;
    }

    /**
     * Whether this is a sale to a business in another member state that accounts for the tax itself.
     *
     * The one population both the booking export and the recapitulative statement are about, decided here
     * so they cannot disagree about it. Only a document issued to the buyer: on a self-billed settlement
     * `reverse_charge` describes the creator's supply to the platform, not a sale. The frozen recipient
     * status answers first, where the document carries one; a document copied from a provider carries none,
     * and there the reverse-charge flag decides, split by the buyer's country. A reverse charge is the
     * union's mechanism, so a buyer whose country is unknown stays in the union.
     */
    public function isUnionReverseChargeSale(): bool
    {
        if ($this->settlement_document_type instanceof SettlementDocumentType) {
            return false;
        }

        if ($this->recipient_tax_status === RecipientTaxStatus::NonUnionBusiness || ! $this->reverse_charge) {
            return false;
        }

        $country = $this->buyerDetail('country');

        return $country === null || UnionMembership::isMember($country);
    }

    /**
     * The buyer's VAT id as the document froze it, in the form a return takes: capitals, no spaces.
     *
     * The id carries its member state as a prefix. Null where the document names none; a caller that needs
     * one has to say so rather than make one up.
     */
    public function buyerVatId(): ?string
    {
        $vatId = $this->buyerDetail('vat_id');

        return $vatId === null ? null : strtoupper((string) preg_replace('/\s+/u', '', $vatId));
    }

    /** A non-empty string detail of the document's frozen buyer, or null. */
    private function buyerDetail(string $key): ?string
    {
        $buyer = $this->getAttribute('buyer');
        $value = is_array($buyer) ? ($buyer[$key] ?? null) : null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * How this document's supply was taxed, as the columns a correction of it carries over.
     *
     * @return array<model-property<self>, mixed>
     */
    public function taxPosition(): array
    {
        $position = [];

        foreach (self::TAX_POSITION as $column) {
            $position[$column] = $this->getAttribute($column);
        }

        return $position;
    }

    /**
     * Whether this row is an invoice correction — a document that corrects another invoice, rather than a
     * charge. It is identified by a reference to what it corrects (the local row or the provider's own
     * number), which drives the accounting direction (DATEV books it "H", not "S") and the e-invoice type
     * code (381/384, not 380). A correction carries positive amounts; the correction's nature — not a sign —
     * is what inverts the meaning, exactly as EN 16931 and a DATEV Haben booking require.
     */
    public function isCorrection(): bool
    {
        return $this->credited_invoice_id !== null || $this->credited_invoice_number !== null;
    }

    /**
     * The number of the invoice this one charges again, where it charges a credited amount again.
     *
     * Such a document is an invoice, not a correction: it is booked "S" and carries type code 380. It names the invoice
     * whose supply it states again, in the e-invoice's preceding-invoice reference (BG-3) and on the page, so a reader
     * does not take it for a second charge for the same sale.
     */
    public function reinstatedInvoiceNumber(): ?string
    {
        if ($this->reinstates_invoice_id === null) {
            return null;
        }

        $number = static::model()::query()->whereKey($this->reinstates_invoice_id)->value('number');

        return is_string($number) ? $number : null;
    }

    /**
     * The language of a document that belongs to this invoice, such as a credit note for it: the invoice's own, so the
     * two read alike whatever the owner prefers by now. An invoice that kept none takes the one a new document would get.
     *
     * @internal
     */
    public function languageOfItsDocuments(): string
    {
        return $this->locale ?? self::languageOfANewDocument($this);
    }

    /**
     * Whether the recipient wrote this document on the supplier's behalf — a Gutschrift in the settlement
     * sense, not a correction.
     *
     * Here rather than in the XML writers' shared concern because both halves of a hybrid document need it and they
     * are rendered by different code. It lived only in the trait, so the machine-readable half said 389 and
     * the half a person opens said nothing — one file contradicting itself, with the conformance-checked
     * half being the correct one, which is why no validator ever complained.
     */
    public function isSelfBilled(): bool
    {
        return $this->settlement_document_type === SettlementDocumentType::SelfBilledInvoice;
    }

    /**
     * Whether a party, in the form a document stores it, names anybody. A name of blanks is none.
     *
     * @param  mixed  $party  a party as a JSON column decodes it, which holds whatever was written there
     *
     * @internal
     */
    public static function isNamedParty(mixed $party): bool
    {
        $name = is_array($party) ? ($party['name'] ?? null) : null;

        return is_string($name) && trim($name) !== '';
    }

    /**
     * Whether a seller stored on this document names one. A seller without a name counts as none: it can still be
     * written, and a rendering asks `SellerPartyResolver` for one. A settlement is the exception, and every stored
     * seller counts there, because it is the merchant's, stated by whoever issued the document, and the default
     * resolver would name the platform in its place.
     *
     * @param  mixed  $seller  the stored seller as the JSON column decodes it, null where the document holds none
     *
     * @internal
     */
    public function namesASeller(mixed $seller): bool
    {
        return $this->getAttribute('settlement_document_type') === null ? self::isNamedParty($seller) : $seller !== null;
    }

    /**
     * Whether this document states a sale an earlier document already stated.
     *
     * A buyer who took a short receipt may ask for a full invoice afterwards. They get a real document with
     * its own number, and the receipt they already hold is not touched — reaching back to change an issued
     * document is what a numbered series exists to prevent.
     *
     * Which leaves two documents over one sale. Everything that sums documents has to skip this one, or the
     * sale is counted twice and tax is declared that was never taken. That is the only thing this predicate
     * is for, and every aggregate in the package asks it.
     */
    public function isReissue(): bool
    {
        return $this->reissue_of_invoice_id !== null;
    }

    /**
     * When the document this one corrects was issued, or null when it corrects nothing reachable.
     *
     * A correction belongs to a return period, and which period is decided by the original's date, not its
     * own: that is what "correcting the second quarter" means. Reading it from the corrected row rather than
     * carrying a copy is deliberate — a copy is a second place for the date to live, and a correction whose
     * copy drifted would be declared against a quarter it does not correct.
     *
     * Null when the correction names only a number the package cannot resolve to a row, which is the case
     * for a document issued elsewhere. A caller that needs the period then has to be told, not guess.
     */
    public function correctedIssuedAt(): ?CarbonImmutable
    {
        if ($this->credited_invoice_id === null) {
            return null;
        }

        $issued = static::model()::query()->whereKey($this->credited_invoice_id)->first()?->issued_at;

        return $issued instanceof Carbon ? CarbonImmutable::parse($issued->toIso8601String()) : null;
    }

    /** Whether a creator's objection has taken away this document's effect as an invoice. */
    public function invoiceEffectRevoked(): bool
    {
        return $this->invoice_effect_revoked_at !== null;
    }

    /**
     * Whether this document's invoice effect is void for an accounting period that starts on the given day.
     *
     * The objection works ex nunc — from the taxation period of the objection forward — so a period that
     * starts on or after the first day of the objection's month is void, and any earlier period (the one the
     * document was originally booked in) is untouched. That is what keeps the objection from rewriting a past
     * declaration: the input booked before it stands, and only the current and following periods drop it.
     */
    public function invoiceEffectVoidForPeriod(CarbonInterface $periodStart): bool
    {
        $revokedAt = $this->invoice_effect_revoked_at;

        return $revokedAt !== null && $revokedAt->copy()->startOfMonth()->lessThanOrEqualTo($periodStart);
    }

    public function toDto(?string $downloadUrl = null): Invoice
    {
        return new Invoice(
            id: (string) $this->id,
            date: $this->issued_at ?? $this->created_at ?? Carbon::now(),
            total: $this->total(),
            status: $this->status,
            number: $this->number,
            downloadUrl: $downloadUrl,
        );
    }

    /**
     * Whoever the document was issued to or for — the creator on a settlement, the buyer on a receipt.
     *
     * A relation rather than a hand-rolled morph lookup, because the correction path has to reach the
     * creator's standing and a second resolution of the same two columns is a second place it can be
     * resolved differently.
     *
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Whether a document states the seller and the posture of the one it corrects, charges again or restates.
     *
     * @param  array<array-key, mixed>  $seller  the seller the new document states
     */
    private static function repeatsTheSellerItRefersTo(self $invoice, SellerOfRecordPosture $posture, array $seller): bool
    {
        $reference = $invoice->getAttribute('credited_invoice_id')
            ?? $invoice->getAttribute('reinstates_invoice_id')
            ?? $invoice->getAttribute('reissue_of_invoice_id');

        if ($reference === null) {
            return false;
        }

        $referred = static::model()::query()->whereKey($reference)->first(['seller', 'seller_posture']);

        // Loose on purpose: the same party in another key order is the same party, and MySQL reorders the keys.
        return $referred instanceof self && $referred->seller_posture === $posture && $referred->seller == $seller;
    }

    /**
     * Writes the seller the application names onto a document that is being written, and none where it cannot or where
     * its answer has no name.
     *
     * A document that names no seller asks the resolver again on every rendering.
     */
    private static function freezeCurrentSeller(self $invoice): void
    {
        // The cast encodes the value as it is assigned, and refuses one it cannot encode, such as a name that is
        // not UTF-8.
        self::askTheApplication($invoice, static function () use ($invoice): void {
            $seller = Container::getInstance()->make(SellerPartyResolver::class)->sellerFor($invoice)->toArray();

            if (self::isNamedParty($seller)) {
                $invoice->setAttribute('seller', $seller);
            }
        });
    }

    /**
     * Writes the application's note onto a document that is being written, worded in its language, and none where it
     * cannot.
     */
    private static function freezeCurrentNote(self $invoice): void
    {
        self::askTheApplication($invoice, static function () use ($invoice): void {
            $note = trim($invoice->withLocale(
                $invoice->locale,
                static fn (): ?string => Container::getInstance()->make(InvoiceNote::class)->for($invoice),
            ) ?? '');

            if ($note === '') {
                return;
            }

            // A text column takes such bytes on one engine and refuses the whole row on another.
            if (! mb_check_encoding($note, 'UTF-8') || str_contains($note, "\0")) {
                throw new UnexpectedValueException('The note of the invoice is not UTF-8 text, so the document carries none.');
            }

            $invoice->note = $note;
        });
    }

    /**
     * Asks the application for a part of a document that is being written, and lets the document go without it where
     * that fails.
     *
     * What throws here is the application's defect, and so is an answer the column cannot hold. A document for money
     * that moved must not fail for either, so the failure is reported. Inside a transaction the application is asked
     * behind a savepoint, because on PostgreSQL a statement of its own that failed would otherwise abort the
     * transaction the document is written in. A deadlock is passed on: the server has already ended that transaction,
     * and there is nothing left to carry on in.
     *
     * @param  Closure(): void  $askAndAssign  asks and writes the answer onto the document
     */
    private static function askTheApplication(self $invoice, Closure $askAndAssign): void
    {
        $connection = $invoice->getConnection();

        try {
            $connection->transactionLevel() > 0 ? $connection->transaction($askAndAssign) : $askAndAssign();
        } catch (DeadlockException $deadlock) {
            throw $deadlock;
        } catch (Throwable $failure) {
            self::reportToTheApplication($failure);
        }
    }

    /**
     * Announces a document once the transaction it was written in commits, the outermost one included, so a write that
     * rolls back announces nothing. What a listener throws is reported: the document stands either way, and the code
     * that committed carries on.
     */
    private static function announceIssued(self $invoice): void
    {
        $invoice->getConnection()->afterCommit(static function () use ($invoice): void {
            // With no transaction open the listeners are reached here, in the middle of the insert, before Eloquent has
            // taken the new values as the stored ones, and one that saved the document would be refused for changing it.
            // So they get a copy that has.
            $announced = clone $invoice;
            $announced->syncOriginal();

            try {
                Container::getInstance()->make(Dispatcher::class)->dispatch(new InvoiceIssued($announced));
            } catch (Throwable $unheard) {
                self::reportToTheApplication($unheard);
            }
        });
    }

    /**
     * Hands a failure to the application's exception handler, where one is bound.
     *
     * Through the contract rather than Foundation's `report()` helper, which this package does not require.
     */
    private static function reportToTheApplication(Throwable $failure): void
    {
        $container = Container::getInstance();

        if ($container->bound(ExceptionHandler::class)) {
            $container->make(ExceptionHandler::class)->report($failure);
        }
    }

    /**
     * The language a new document is written in: its owner's preferred one, or the application's.
     *
     * The owner is read only where its model can state a preference at all, so creating a document for any other
     * owner, or for an owner type that names no model as a platform's own documents do, reads nothing.
     */
    private static function languageOfANewDocument(self $invoice): string
    {
        $type = $invoice->getAttribute('owner_type');
        $class = is_string($type) ? (Relation::getMorphedModel($type) ?? $type) : null;
        $prefers = is_string($class) && is_subclass_of($class, Model::class) && is_subclass_of($class, HasLocalePreference::class);

        // The rule the lines the package writes itself follow too, so a document and its lines agree.
        return LineDescriptions::languageFor($prefers ? $invoice->owner()->first() : null);
    }

    /**
     * The line of this document that settles a given routed charge, or null where none does.
     *
     * ## Why this lives on the model
     *
     * For the same reason {@see scopePlacedIn()} does, one paragraph down: two readers need the same
     * answer. A refund's arithmetic needs the line's terms and rate; the correcting document needs its
     * frozen characteristics. Two resolutions of one lookup are two chances to resolve it differently, and
     * the one that drifted would be the one nobody re-reads.
     *
     * ## Why a line and not the header
     *
     * A collective settlement carries a month, so its header states no archetype, no commission and no
     * rate — a month has no single one of those. The line does. A per-transaction settlement keeps them on
     * its header because there the header is the line, which is why that case answers null here and its
     * readers fall back to the header without a special case.
     *
     * Matched on the provider and the reference, never the reference alone: it is unique only per provider,
     * so a second driver's identical reference would hand back a stranger's line.
     *
     * Typed as an arbitrary-keyed array rather than a string-keyed one, which is what a JSON column can
     * actually promise. Claiming string keys would be a claim about data written by a caller.
     *
     * @return array<array-key, mixed>|null
     */
    public function lineSettling(string $provider, string $reference): ?array
    {
        $lines = $this->getAttribute('lines');

        if (! is_array($lines)) {
            return null;
        }

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            if (($line['charge_provider'] ?? null) === $provider && ($line['charge_reference'] ?? null) === $reference) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Narrow to the documents a counting period contains — the one place that rule lives.
     *
     * A document that corrects nothing is placed by its own date. A correction is placed by the configured
     * attribution: either by its own date, or by the date of the document it credits, which pulls it back
     * into the period whose figure it undoes. The second is the shipped default.
     *
     * ## Why this is a scope and not a private method
     *
     * Two queries need it: the counter and the reporting run's roster. A roster filtering on `issued_at` alone
     * would, under the shipped attribution, enter a seller whose only activity in a year was a correction of
     * an older settlement and then give them a row of zeros, because the counters place that correction in the
     * previous year.
     *
     * A row of zeros is not an empty answer. It states that a seller received nothing, which is a claim
     * about their year, and it is exactly what `SellerReportingPeriod` documents itself as avoiding. The
     * roster and the figures have to ask the same question, and the only way to be sure of that is for there
     * to be one question.
     *
     * Read through the credited row rather than copied onto the correction: a copy would be a second place
     * for the original's date to live, and the two would part company the first time one was amended.
     *
     * @param  Builder<InvoiceRecord>  $query
     * @return Builder<InvoiceRecord>
     */
    public function scopePlacedIn(Builder $query, CountingPeriod $period, ReversalAttribution $attribution): Builder
    {
        // In UTC, the zone `issued_at` holds: the period's bounds are local midnights (see UtcDateTime).
        $from = $period->from->utc()->toDateTimeString();
        $until = $period->until->utc()->toDateTimeString();

        return $query
            ->whereNotNull('issued_at')
            ->where(function (Builder $window) use ($from, $until, $attribution): void {
                $window->where(function (Builder $own) use ($from, $until): void {
                    $own->whereNull('credited_invoice_id')
                        ->where('issued_at', '>=', $from)
                        ->where('issued_at', '<', $until);
                });

                if ($attribution === ReversalAttribution::ReversalPeriod) {
                    $window->orWhere(function (Builder $reversal) use ($from, $until): void {
                        $reversal->whereNotNull('credited_invoice_id')
                            ->where('issued_at', '>=', $from)
                            ->where('issued_at', '<', $until);
                    });

                    return;
                }

                $window->orWhere(function (Builder $original) use ($from, $until): void {
                    $original->whereNotNull('credited_invoice_id')
                        ->whereExists(function (QueryBuilder $credited) use ($from, $until): void {
                            $credited->select('id')
                                ->from('billing_invoices as credited')
                                ->whereColumn('credited.id', 'billing_invoices.credited_invoice_id')
                                ->where('credited.issued_at', '>=', $from)
                                ->where('credited.issued_at', '<', $until);
                        });
                });
            });
    }
}
