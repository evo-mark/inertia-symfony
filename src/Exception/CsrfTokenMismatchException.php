<?php

declare(strict_types=1);

namespace EvoMark\InertiaSymfonyBundle\Exception;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * An unsafe request to a CSRF-protected Inertia handler came without a valid
 * token, usually because the session it belonged to expired.
 *
 * Answered with a 419, the status the Laravel adapter uses, so an exception
 * handler registered with Inertia::handleExceptionsUsing() can tell it apart
 * and, say, redirect back with a "page expired" message.
 */
final class CsrfTokenMismatchException extends HttpException
{
    public const int STATUS_CODE = 419;

    public function __construct(string $message = 'CSRF token mismatch.', ?\Throwable $previous = null)
    {
        parent::__construct(self::STATUS_CODE, $message, $previous);
    }
}
