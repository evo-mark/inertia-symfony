<?php

namespace EvoMark\InertiaSymfonyBundle\EventListener;

use EvoMark\InertiaSymfonyBundle\Services\InertiaHandlers;
use EvoMark\InertiaSymfonyBundle\Support\Header;
use EvoMark\InertiaSymfonyBundle\Support\SessionKey;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Shares the `errors` prop on every request as an always prop, so partial
 * reloads include it too.
 *
 * Errors are read (and removed, like a flash) from the {@see SessionKey::ERRORS}
 * session attribute, shaped `array<bag, array<field, string|list<string>>>`.
 * Only the first message per field is sent.
 */
final class ValidationErrorsListener
{
    /**
     * @param InertiaHandlers $handlers provide the request's handler, which receives the
     *                                  shared `errors` prop and decides whether every
     *                                  message per field is sent
     */
    public function __construct(private InertiaHandlers $handlers)
    {
    }

    /**
     * Share the `errors` prop for the request.
     */
    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $inertia = $this->handlers->forRequest($request)->inertia;

        $inertia->share('errors', $inertia->always(fn (): object => $this->resolveValidationErrors($request)));
    }

    /**
     * Resolve validation errors for client-side use.
     */
    public function resolveValidationErrors(Request $request): object
    {
        // Only read a session the client already has, so pages don't start one.
        if (!$request->hasPreviousSession()) {
            return (object) [];
        }

        $bags = $request->getSession()->remove(SessionKey::ERRORS);

        if (!\is_array($bags) || [] === $bags) {
            return (object) [];
        }

        $allErrors = $this->handlers->forRequest($request)->config->withAllErrors();

        $bags = array_map(
            static fn (array $bag): object => (object) array_map(
                static fn (string|array $messages): string|array => match (true) {
                    !\is_array($messages) => $allErrors ? [$messages] : $messages,
                    $allErrors => array_values($messages),
                    default => (string) reset($messages),
                },
                $bag,
            ),
            $bags,
        );

        if (isset($bags['default']) && $errorBag = $request->headers->get(Header::ERROR_BAG)) {
            return (object) [$errorBag => $bags['default']];
        }

        return $bags['default'] ?? (object) $bags;
    }
}
