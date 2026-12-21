<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Stripe;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Pushery\Billing\Contracts\CustomerDirectory;

/**
 * Resolves a Stripe customer reference back to the local billing owner by looking it up on the
 * configured customer model's reference column (Cashier stores it in `stripe_id`). This is the seam
 * the webhook effects use to act on the right account. It fails soft — an unconfigured model, a
 * misconfigured class, or an unknown reference all return null rather than throwing, so a clone
 * without a billable model still boots and a stray webhook is ignored.
 *
 * A customer the application hides is still found. The provider goes on billing a customer the application has
 * soft-deleted or scoped to another tenant, and an invoice it finalizes or a payment it takes for that customer is
 * still this application's to record. The application's own view is asked first, so a row it shows wins over a
 * hidden one that carries the same reference.
 *
 * `billing.customer.models` names further models that own a provider customer on the same column, such as an order
 * that pays before the account it creates exists. The customer model is asked first, then each of them in the order
 * listed, the rows the application shows before the hidden ones. An entry that is no Eloquent model is passed over.
 */
final readonly class StripeCustomerDirectory implements CustomerDirectory
{
    public function __construct(private Repository $config) {}

    public function ownerForReference(string $customerReference): ?Model
    {
        $models = $this->models();
        $column = $this->config->get('billing.customer.column', 'stripe_id');
        $column = is_string($column) ? $column : 'stripe_id';

        foreach ($models as $model) {
            $owner = $model::query()->where($column, $customerReference)->first();

            if ($owner instanceof Model) {
                return $owner;
            }
        }

        foreach ($models as $model) {
            $owner = $model::query()->withoutGlobalScopes()->where($column, $customerReference)->first();

            if ($owner instanceof Model) {
                return $owner;
            }
        }

        return null;
    }

    /**
     * The customer model, then each further model, every one an Eloquent model and named once.
     *
     * @return list<class-string<Model>>
     */
    private function models(): array
    {
        $further = $this->config->get('billing.customer.models', []);
        $models = [];

        foreach ([$this->config->get('billing.customer.model'), ...(is_array($further) ? $further : [])] as $model) {
            if (is_string($model) && is_a($model, Model::class, true) && ! in_array($model, $models, true)) {
                $models[] = $model;
            }
        }

        return $models;
    }
}
