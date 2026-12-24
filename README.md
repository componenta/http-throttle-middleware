# Componenta HTTP Throttle Middleware

PSR-15 rate limiting middleware using the contracts and policies from [Componenta Rate Limiter](https://github.com/componenta/rate-limiter).

## Installation

```bash
composer require componenta/http-throttle-middleware
```

Requires 64-bit PHP 8.4 or newer within the dependency constraints.

## Usage

Configure a core limiter with the appropriate policy and backend, then inject it:

```php
use Componenta\Http\Middleware\Throttle\ThrottleMiddleware;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\RateLimiter;

$limiter = new RateLimiter('http', new FixedWindowPolicy(60, 60_000), $backend);
$middleware = new ThrottleMiddleware($limiter, $responseFactory);
```

The backend and PSR-17 response factory are supplied by the application. Core policy durations are milliseconds. Use a shared atomic backend such as [Rate Limiter Redis](https://github.com/componenta/rate-limiter-redis) for quotas shared across workers. The in-memory backend is process-local.

The default identity is the trusted `client_ip` request attribute or `REMOTE_ADDR`. [Componenta IP Address](https://github.com/componenta/ip-address) normalizes IPv4 and IPv4-mapped IPv6 to the same quota key. Missing or invalid addresses, including addresses with surrounding spaces, share the fallback key. A custom `keyResolver` can return a non-empty application identity (subject to the core key contract). Set trusted proxy attributes only through trusted application middleware.

A trusted route may supply a configured core limiter:

```php
$request = $request->withAttribute(ThrottleMiddleware::ATTR_RATE_LIMIT, $loginLimiter);
```

Use distinct core namespaces for independent quotas. A route limiter replaces the default limiter for that request; absence or null uses the default. Invalid attributes and limiter failures propagate, without allowing the request or retrying consumption.

On admission the handler runs once and the response receives `X-RateLimit-Limit` and `X-RateLimit-Remaining` from the core snapshot. On denial the handler is not called; the middleware returns 429, `Cache-Control: no-store`, quota headers, and `Retry-After` rounded upward to whole seconds. Do not share personalized quota headers through a response cache.

The package contains no separate rate limiter or storage implementation. The former non-atomic PSR-16 limiter is not supported. The local-file backend migration is tracked separately in [the unification plan](docs/rate-limiter-unification.md); the branch is not a release.

Run checks with `composer check`.
