<?php

namespace EvoMark\InertiaSymfonyBundle\EventListener;

use EvoMark\InertiaSymfonyBundle\Attribute\EncryptHistory;
use EvoMark\InertiaSymfonyBundle\Services\InertiaHandlers;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * Applies #[EncryptHistory] and the `_encrypt_history` route default to the
 * request, overriding the `history.encrypt` config for it.
 *
 * The route default wins over the attribute, since one controller can serve
 * several routes; an action's attribute wins over its class's.
 */
final class EncryptHistoryListener
{
    /**
     * The route default (or request attribute) that sets encryption for a route.
     */
    public const string ROUTE_DEFAULT = '_encrypt_history';

    /**
     * @param InertiaHandlers $handlers provide the request's handler, which receives the encryption setting
     */
    public function __construct(private InertiaHandlers $handlers)
    {
    }

    /**
     * Apply the route default or #[EncryptHistory] attribute of the controller about to run.
     */
    public function __invoke(ControllerEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $inertia = $this->handlers->forRequest($request)->inertia;
        $routeDefault = $request->attributes->get(self::ROUTE_DEFAULT);

        if (null !== $routeDefault) {
            $inertia->encryptHistory(filter_var($routeDefault, \FILTER_VALIDATE_BOOL));

            return;
        }

        // Class attributes come first, so an action's attribute is applied last.
        $attributes = $event->getAttributes(EncryptHistory::class);

        if ([] !== $attributes) {
            $inertia->encryptHistory(end($attributes)->encrypt);
        }
    }
}
