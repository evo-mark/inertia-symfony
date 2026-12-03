<?php

namespace EvoMark\InertiaSymfonyBundle\EventListener;

use EvoMark\InertiaSymfonyBundle\Http\ExceptionResponse;
use EvoMark\InertiaSymfonyBundle\Http\Response as InertiaResponse;
use EvoMark\InertiaSymfonyBundle\Services\InertiaHandlers;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Passes thrown exceptions to the callback registered with
 * Inertia::handleExceptionsUsing(), which can answer with an Inertia error page
 * or any other response instead of Symfony's error page.
 *
 * Runs after the exception is logged (priority 0) and before Symfony's error
 * page is rendered (priority -128). The kernel.response listeners still run on
 * the response it sets, so redirects become 303s and so on as usual.
 */
final class ExceptionListener
{
    /**
     * @param InertiaHandlers $handlers provide the request's handler, which holds the exception handler and renders error pages
     */
    public function __construct(private InertiaHandlers $handlers)
    {
    }

    /**
     * Pass the exception to the registered handler and use the response it returns, if any.
     */
    public function __invoke(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $inertia = $this->handlers->forRequest($request)->inertia;

        if (null === $handler = $inertia->getExceptionHandler()) {
            return;
        }

        $exception = new ExceptionResponse($event->getThrowable(), $request, $inertia);

        $result = $handler($exception);

        if ($result instanceof ExceptionResponse) {
            if ($result->isRendered()) {
                $event->setResponse($result->toResponse());
            }

            return;
        }

        if ($result instanceof InertiaResponse) {
            $event->setResponse($result->toResponse($request)->setStatusCode($exception->statusCode()));

            return;
        }

        if ($result instanceof Response) {
            $event->setResponse($result);
        }
    }
}
