<?php

declare(strict_types=1);

namespace Pushery\Billing\Webhooks;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Pushery\Billing\Events\AccountPaymentChanged;
use Pushery\Billing\Events\BillingDomainEvent;
use Pushery\Billing\Events\HasDeprecatedAlias;
use Pushery\Billing\Models\BillingWebhookEvent;

/**
 * The neutral effect bus: side-effects register against a domain-event class and run when a matching
 * event is dispatched. Effects listen on stable domain events (PaymentSucceeded,
 * SubscriptionStateChanged, …), never on provider strings, so the same effect works for every driver.
 *
 * Effects are registered by class name, not as closures, and that is what makes the rest possible: each
 * one is dispatched as its own queued job. So an effect that throws does not take the ones after it down
 * with it, each retries on its own, and each leaves a record of what it did or still owes.
 *
 * That isolation needs an asynchronous connection. On `sync` the jobs run inline, in the webhook's own
 * request, so one that throws stops the effects after it and the host event, and the provider reads a 500.
 * `billing:doctor` warns about such a connection.
 *
 * Each event is also fired through Laravel's own dispatcher, so a consuming app can Event::listen for a
 * domain event or Event::fake it in a test — the package's own effects run either way. The dispatcher is
 * resolved at dispatch time, not injected: this registry is a boot-resolved singleton, and a later
 * Event::fake() swaps the container's dispatcher, so an injected one would be the pre-fake instance.
 */
final class WebhookEffectRegistry
{
    /** @var array<string, list<class-string>> */
    private array $effects = [];

    /**
     * @param  class-string<BillingDomainEvent>  $eventClass
     * @param  class-string  $effectClass  an invokable class: __invoke(BillingDomainEvent): void
     */
    public function on(string $eventClass, string $effectClass): void
    {
        $this->effects[$eventClass][] = $effectClass;
    }

    /**
     * The effects registered for this event that it reaches, in registration order.
     *
     * A payment a live account made in test mode moved no money, so its report reaches only an effect that implements
     * ReceivesTestPaymentsOfALiveAccount. The dispatch, a replay and its count all read this list, so none of them
     * hands such a report to another effect.
     *
     * @return list<class-string>
     */
    public function for(BillingDomainEvent $event): array
    {
        $effects = $this->effects[$event::class] ?? [];

        if ($event instanceof AccountPaymentChanged && $event->isTestPaymentOfALiveAccount()) {
            return array_values(array_filter(
                $effects,
                static fn (string $effect): bool => is_a($effect, ReceivesTestPaymentsOfALiveAccount::class, true),
            ));
        }

        return $effects;
    }

    /**
     * Queue every effect the event reaches, each isolated in its own job, then fire it for the host.
     *
     * The host's own listeners hear every event, a test payment of a live account included, so a listener that acts on
     * a payment asks AccountPaymentChanged::isTestPaymentOfALiveAccount() first.
     */
    public function dispatch(BillingDomainEvent $event, BillingWebhookEvent $delivery): void
    {
        $deliveryId = $delivery->getKey();

        foreach ($this->for($event) as $effectClass) {
            Bus::dispatch(new HandleWebhookEffect(
                $effectClass,
                $event,
                $delivery->provider,
                $delivery->event_id,
                is_int($deliveryId) ? $deliveryId : null,
            )->forAccount($delivery->account_reference));
        }

        // Fire through the framework too, so a host app can listen or fake. Resolved here, not injected,
        // so a test's Event::fake() (which rebinds the dispatcher after boot) is honored.
        Event::dispatch($event);

        // A renamed event fires under its former name too, for one deprecation window, so a host that still
        // listens for the old class is not silently dropped. The alias reaches framework listeners only — it
        // is not run through the registered effects above, so the package never persists the same event twice.
        if ($event instanceof HasDeprecatedAlias) {
            Event::dispatch($event->deprecatedAlias());
        }
    }
}
