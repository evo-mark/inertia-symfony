# CSRF protection

With the `csrf` option, the Inertia client protects your forms against cross-site
request forgery on its own, as it does with the Laravel adapter. You don't pass a
token to pages or put it in forms.

```sh
composer require symfony/security-csrf
```

```yaml
# config/packages/evo_mark_inertia_symfony.yaml
evo_mark_inertia_symfony:
    csrf: true
```

Symfony Flex enables `framework.csrf_protection` when it installs
`symfony/security-csrf`. If your app doesn't use Flex, enable it yourself.

## How it works

1. Every response carries the session's CSRF token in an `XSRF-TOKEN` cookie.
   The cookie isn't `HttpOnly`, so the page's JavaScript can read it.
2. Before each same-origin request, Inertia's HTTP client copies that cookie into
   an `X-XSRF-TOKEN` header. Inertia does this by default; you don't configure it.
3. Every unsafe request (`POST`, `PUT`, `PATCH`, `DELETE`) has to carry a valid
   token. Requests without one get a `419` response before they reach the
   security firewall or your controller.

Another site can make the browser send your cookies, but it can't read them, so
it can't set the header.

The token is masked afresh on every response, as Symfony does against BREACH. The
cookie therefore changes on each response, and every value it has held stays
valid until the session ends.

## Forms submitted without Inertia

A form posted by the browser itself, not by Inertia's client, can't send the
header. Put the token in a `_token` field instead:

```twig
<form method="post" action="{{ path('report_export') }}">
    <input type="hidden" name="_token" value="{{ csrf_token('inertia') }}">
</form>
```

A `fetch()` call can set the `X-XSRF-TOKEN` header from the cookie, or send
`_token` in its JSON body.

Set `field_name` to change the field, or set it to `null` to accept only the header.

## Excluding routes

Webhooks, and API endpoints called by other servers, have no token to send.
Exclude whole paths with regexes:

```yaml
evo_mark_inertia_symfony:
    csrf:
        enabled: true
        except: ['^/webhooks/', '^/api/']
```

Or exclude a single route with the `_inertia_csrf` default:

```php
#[Route('/webhooks/stripe', methods: ['POST'], defaults: ['_inertia_csrf' => false])]
public function stripe(): Response
```

Excluded routes are also not sent the cookie.

::: warning The default handler covers the whole app
The root configuration is the handler for every route that doesn't name another
one with `_inertia`. With `csrf` enabled there, every unsafe request in the
application is checked, not just Inertia pages. Exclude anything that is called
from outside, or enable `csrf` only on a [named handler](/guide/handlers).
:::

## Handling a mismatch

A request without a valid token throws `CsrfTokenMismatchException`, a `419`.
This usually means the session expired while the page was open. To show a
friendlier response, handle it in an [exception handler](/guide/errors):

```php
use EvoMark\InertiaSymfonyBundle\Exception\CsrfTokenMismatchException;

$inertia->handleExceptionsUsing(function (ExceptionResponse $response) use ($inertia) {
    if ($response->exception instanceof CsrfTokenMismatchException) {
        return $inertia->back();
    }

    return null;
});
```

## Symfony's own CSRF checks

The login form authenticator, the logout listener and `#[IsCsrfTokenValid]` read
their token from the request body. They don't read the header.

On routes this option protects, they are redundant. You can turn them off (for
example `logout: { enable_csrf: false }`), or keep them and send their tokens as
before. A custom authenticator that wants its own check can read
`X-XSRF-TOKEN` with the `inertia` token ID.

## Options

| Option | Default | |
| --- | --- | --- |
| `enabled` | `false` | Send the cookie and check unsafe requests. `csrf: true` is short for this. |
| `token_id` | `inertia` | The CSRF token ID. Don't list it in `framework.csrf_protection.stateless_token_ids`, whose tokens aren't secret. |
| `cookie_name` | `XSRF-TOKEN` | The cookie the token is sent in. Inertia's client reads this name by default. |
| `header_name` | `X-XSRF-TOKEN` | The header the token is expected in. Inertia's client sends this name by default. |
| `field_name` | `_token` | The body field checked when the header is missing. `null` for none. |
| `except` | `[]` | Path regexes that are neither checked nor sent the cookie. |

If you rename the cookie or header, pass the same names to Inertia's client with
`http.setClient({ xsrfCookieName, xsrfHeaderName })` (see the Inertia docs).

Each [handler](/guide/handlers) opts in separately. Handlers that use the same
cookie name must use the same `token_id`, because they share one cookie.
