<?php

declare(strict_types=1);

namespace Pushery\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Pushery\Billing\Casts\UtcDateTime;
use Pushery\Billing\Models\Concerns\Replaceable;
use Pushery\Billing\Models\Concerns\StoresMomentsWithTheirOffset;

/**
 * That a correction of an invoice's tax rate was announced, and at which rate of the period's last day.
 *
 * @property int $id
 * @property int $invoice_id
 * @property int $rate_bps
 * @property Carbon $announced_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class TaxRateCorrectionNotice extends Model
{
    use Replaceable;
    use StoresMomentsWithTheirOffset;

    protected $table = 'billing_tax_rate_correction_notices';

    /** @var list<string> */
    protected $fillable = ['invoice_id', 'rate_bps', 'announced_at'];

    /** @var array<string,string> */
    protected $casts = [
        'invoice_id' => 'integer',
        'rate_bps' => 'integer',
        'announced_at' => UtcDateTime::class,
    ];
}
