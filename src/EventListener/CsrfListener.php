<?php

declare(strict_types=1);

namespace EvoMark\InertiaSymfonyBundle\EventListener;

use EvoMark\InertiaSymfonyBundle\Config\InertiaConfig;
use EvoMark\InertiaSymfonyBundle\Exception\CsrfTokenMismatchException;
use EvoMark\InertiaSymfonyBundle\Services\InertiaHandlers;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * CSRF protection for handlers with `csrf` enabled, which the Inertia client
 * takes part in on its own, as with the Laravel adapter.
 *
 * Every response carries the session's CSRF token in a cookie the page's
 * JavaScript can read (`XSRF-TOKEN`). Inertia's HTTP client copies it into a
 * header (`X-XSRF-TOKEN`) on each same-origin request, and every unsafe request
 * (POST, PUT, PATCH, DELETE) must carry a valid token there, or in the body
 * field for forms submitted without the client. Anything else gets a
 * {@see CsrfTokenMismatchException}, a 419.
 *
 * Another site can't read the cookie, so it can't send the header either.
 *
 * Routes opt out with the `_inertia_csrf` default set to false; paths opt out
 * with the `csrf.except` regexes.
 */
final class CsrfListener
{
    /**
     * The route default (or request attribute) that, set to false, skips CSRF protection for a route.
     */
    public const string ROUTE_DEFAULT = '_inertia_csrf';

    /**
     * @param InertiaHandlers                $handlers provide the request's handler and its `csrf` settings
     * @param CsrfTokenManagerInterface|null $tokens   issues and checks tokens, null while framework.csrf_protection is disabled
     */
    public function __construct(
        private InertiaHandlers $handlers,
        private ?CsrfTokenManagerInterface $tokens,
    ) {
    }

    /**
     * Reject an unsafe request to a protected route without a valid token.
     *
     * @throws CsrfTokenMismatchException
     */
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || $request->isMethodSafe()) {
            return;
        }

        $config = $this->handlers->forRequest($request)->config;

        if (!$this->isProtected($request, $config)) {
            return;
        }

        $token = $this->submittedToken($request, $config);

        if (null === $token || !$this->tokens()->isTokenValid(new CsrfToken($config->getCsrfTokenId(), $token))) {
            throw new CsrfTokenMismatchException();
        }
    }

    /**
     * Send the session's token in the cookie the Inertia client reads.
     *
     * The token is masked afresh each time (against BREACH), so the cookie
     * changes on every response while staying valid for the session.
     */
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !$request->hasSession()) {
            return;
        }

        $config = $this->handlers->forRequest($request)->config;

        if (!$this->isProtected($request, $config)) {
            return;
        }

        $token = $this->tokens()->getToken($config->getCsrfTokenId())->getValue();

        // Readable by JavaScript (not HttpOnly) by design: it is only useful to same-origin scripts.
        $event->getResponse()->headers->setCookie(Cookie::create(
            $config->getCsrfCookieName(),
            $token,
            secure: $request->isSecure(),
            httpOnly: false,
            sameSite: Cookie::SAMESITE_LAX,
        ));
    }

    /**
     * Whether the request's handler enables CSRF protection, and neither the
     * route nor the `except` paths opt it out.
     */
    private function isProtected(Request $request, InertiaConfig $config): bool
    {
        if (!$config->isCsrfEnabled()) {
            return false;
        }

        if (false === filter_var($request->attributes->get(self::ROUTE_DEFAULT, true), \FILTER_VALIDATE_BOOL)) {
            return false;
        }

        $path = rawurldecode($request->getPathInfo());

        foreach ($config->getCsrfExcept() as $pattern) {
            if (preg_match('{'.$pattern.'}', $path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The token from the header, else from the body field.
     */
    private function submittedToken(Request $request, InertiaConfig $config): ?string
    {
        $token = $request->headers->get($config->getCsrfHeaderName());

        if ((null === $token || '' === $token) && null !== $field = $config->getCsrfFieldName()) {
            try {
                $token = $request->getPayload()->get($field);
            } catch (BadRequestException|JsonException) {
                $token = null;
            }
        }

        return \is_string($token) && '' !== $token ? $token : null;
    }

    private function tokens(): CsrfTokenManagerInterface
    {
        return $this->tokens ?? throw new \LogicException('Inertia CSRF protection needs Symfony\'s CSRF token manager: enable "framework.csrf_protection".');
    }
}
