<?php

declare(strict_types=1);

namespace Pushery\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Pushery\Billing\Models\Concerns\Replaceable;
use Pushery\Billing\Models\Concerns\StoresMomentsWithTheirOffset;

/**
 * A referral the application rewards and names by its own key, because no row of this package stands for it.
 *
 * A credit movement names its cause by a row of this package, and a referral whose referred customer never had a
 * subscription here has none. ReferralRewards keeps one row for each key of the application, found by the key's
 * SHA-256 in `fingerprint`, and the reward's ledger entry names that row. `reference` is the key as it was given.
 *
 * @property int $id
 * @property string $fingerprint
 * @property string $reference
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class Referral extends Model
{
    use Replaceable;
    use StoresMomentsWithTheirOffset;

    /**
     * The name a reward's ledger entry gives this row as its cause.
     *
     * An alias rather than the class name, registered in the morph map by the service provider: the entry names the
     * row the same way on a host that enforces a morph map, and on one that replaces this model with its own class.
     */
    public const string MORPH_ALIAS = 'billing_referral';

    protected $table = 'billing_referrals';

    /** @var list<string> */
    protected $fillable = ['fingerprint', 'reference'];
}
