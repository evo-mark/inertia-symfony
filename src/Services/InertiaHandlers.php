<?php

declare(strict_types=1);

namespace EvoMark\InertiaSymfonyBundle\Services;

use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The configured Inertia handlers, and the one that serves a request.
 *
 * A route picks its handler with the `_inertia` default (or a listener sets the
 * request attribute); requests without one are served by the `default` handler.
 *
 *     $routes->import('../src/Controller', 'attribute')
 *         ->defaults([InertiaHandlers::ROUTE_DEFAULT => 'admin']);
 */
final class InertiaHandlers
{
    /**
     * The route default (or request attribute) naming the handler for a route.
     */
    public const string ROUTE_DEFAULT = '_inertia';

    /**
     * The handler built from the root `evo_mark_inertia_symfony` configuration.
     */
    public const string DEFAULT = 'default';

    /**
     * @param ContainerInterface $handlers     a locator of {@see InertiaHandler}s by name
     * @param RequestStack       $requestStack provides the request when none is given
     */
    public function __construct(
        private ContainerInterface $handlers,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * Whether a handler with this name is configured.
     */
    public function has(string $name): bool
    {
        return $this->handlers->has($name);
    }

    /**
     * The handler with this name.
     *
     * @throws \InvalidArgumentException when no such handler is configured
     */
    public function get(string $name = self::DEFAULT): InertiaHandler
    {
        if (!$this->handlers->has($name)) {
            throw new \InvalidArgumentException(\sprintf('No Inertia handler named "%s" is configured. Add it under "evo_mark_inertia_symfony.handlers".', $name));
        }

        return $this->handlers->get($name);
    }

    /**
     * The handler serving a request: the one its `_inertia` attribute names,
     * falling back to the main request's (so sub-requests such as error pages
     * stay with their app), then to the default handler.
     */
    public function forRequest(?Request $request = null): InertiaHandler
    {
        $request ??= $this->requestStack->getCurrentRequest();

        $name = $request?->attributes->get(self::ROUTE_DEFAULT)
            ?? $this->requestStack->getMainRequest()?->attributes->get(self::ROUTE_DEFAULT)
            ?? self::DEFAULT;

        return $this->get((string) $name);
    }
}
