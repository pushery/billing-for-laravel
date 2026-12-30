<?php

declare(strict_types=1);

namespace Pushery\Billing\Drivers\Mollie;

use Illuminate\Database\Eloquent\Model;
use Mollie\Api\MollieApiClient;
use Pushery\Billing\Contracts\CanTransactMoney;
use Pushery\Billing\Contracts\PaysAChargeOnAPage;
use Pushery\Billing\Enums\OrderItemType;
use Pushery\Billing\Enums\OrderStatus;
use Pushery\Billing\Exceptions\ChargeNotPayableOnAPage;
use Pushery\Billing\Exceptions\EligibilityDenied;
use Pushery\Billing\Models\Order;
use Pushery\Billing\Models\OrderItem;
use Pushery\Billing\ValueObjects\ClientIntent;
use Throwable;

/**
 * A payment page on Mollie's hosted checkout for a charge on the mandate that is still open.
 *
 * The page is a `first` payment for what the order still owes after the owner's credit, so paying it also grants a
 * mandate. The order is claimed for the page before the payment exists, in one statement that only an open order
 * passes, and it carries the payment's id from then on. That is the state of a charge on the mandate whose payment is
 * in flight, and the engine settles it from the payment's webhook the same way: paid, documented and announced once, or
 * open again where the payment failed, was canceled or expired. The owner's next paid cycle and the rungs of the
 * dunning ladder collect open charges alone, so both leave a charge to the page that holds it.
 */
final readonly class MollieChargePage implements PaysAChargeOnAPage
{
    private const string PROVIDER = 'mollie';

    /** The longest description Mollie takes for a payment. */
    private const int DESCRIPTION_LIMIT = 255;

    public function __construct(
        private MollieApiClient $client,
        private MollieCustomers $customers,
        private CanTransactMoney $eligibility,
        private string $webhookUrl,
    ) {}

    public function payOnAPage(Model $owner, string $reference, string $returnUrl): ClientIntent
    {
        if (! $this->eligibility->check($owner)) {
            throw EligibilityDenied::forMoneyMovement();
        }

        $ownerKey = $owner->getKey();
        $order = is_int($ownerKey) || is_string($ownerKey)
            ? Order::model()::query()
                ->where('reference', Order::CHARGE_ON_THE_MANDATE.$owner->getMorphClass().':'.$ownerKey.':'.$reference)
                ->where('provider', self::PROVIDER)
                ->first()
            : null;

        if (! $order instanceof Order) {
            throw ChargeNotPayableOnAPage::unknown($reference);
        }

        $claimed = Order::model()::query()
            ->whereKey($order->getKey())
            ->where('status', OrderStatus::Open)
            ->update(['status' => OrderStatus::Processing]);

        if ($claimed !== 1) {
            throw ChargeNotPayableOnAPage::notOpen($reference, $order->refresh()->status);
        }

        $amount = $order->total();

        try {
            // Asked once the charge is held, because it can create the customer at Mollie.
            $customer = $this->customers->customerFor($owner);

            // A key of this page's own, so a retried request reaches the payment the first one created, and a page asked
            // for once this one has expired gets a payment of its own. Set right before the call, because the client
            // clears the key after every request.
            $this->client->setIdempotencyKey('charge-page:'.$order->id.':'.bin2hex(random_bytes(8)));

            $payment = $this->client->payments->create([
                'description' => $this->description($order),
                'amount' => ['currency' => $amount->currency, 'value' => $amount->toDecimal()],
                'customerId' => $customer,
                'sequenceType' => 'first',
                'redirectUrl' => $returnUrl,
                'webhookUrl' => $this->webhookUrl,
                'metadata' => ['order' => (string) $order->id],
            ]);
        } catch (Throwable $refused) {
            // No payment came back that could settle the claim, so the charge is open again.
            Order::model()::query()->whereKey($order->getKey())->update(['status' => OrderStatus::Open]);

            throw $refused;
        } finally {
            $this->client->resetIdempotencyKey();
        }

        Order::model()::query()->whereKey($order->getKey())->update(['payment_reference' => (string) $payment->id]);

        // A first payment takes only a method that grants a mandate, so what the owner pays with can be charged
        // off-session afterwards.
        return new ClientIntent(
            driver: self::PROVIDER,
            payload: ['checkout_url' => MollieHostedPages::checkout($payment) ?? '', 'payment_id' => (string) $payment->id],
            offSessionCapable: true,
        );
    }

    /** What the owner reads on the page and on their statement: the first line of the charge, as when the mandate pays it. */
    private function description(Order $order): string
    {
        $line = $order->items()->where('type', '!=', OrderItemType::Credit)->orderBy('id')->first();

        return mb_substr($line instanceof OrderItem ? trim($line->description) : '', 0, self::DESCRIPTION_LIMIT);
    }
}
