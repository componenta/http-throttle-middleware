<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware\Throttle;

use Componenta\RateLimiter\RateLimiterInterface;
use Componenta\RateLimiter\RateLimitResult;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Maps a configured rate limiter's one-unit decision to HTTP. */
final class ThrottleMiddleware implements MiddlewareInterface
{
    /** A configured core RateLimiterInterface supplied by trusted route middleware. */
    public const string ATTR_RATE_LIMIT = 'rate_limit';

    /** @param (\Closure(ServerRequestInterface): string)|null $keyResolver */
    public function __construct(
        private readonly RateLimiterInterface $limiter,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly ?\Closure $keyResolver = null,
    ) {}

    #[\Override]
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        $limiter = $this->resolveLimiter($request);
        $key = $this->resolveKey($request);
        $result = $limiter->consume($key);

        if (!$result->accepted) {
            return $this->tooManyRequests($result);
        }

        return $this->addRateLimitHeaders($handler->handle($request), $result);
    }

    private function resolveLimiter(ServerRequestInterface $request): RateLimiterInterface
    {
        $override = $request->getAttribute(self::ATTR_RATE_LIMIT);
        if ($override === null) {
            return $this->limiter;
        }
        if (!$override instanceof RateLimiterInterface) {
            throw new \InvalidArgumentException('Rate limit override must be a configured RateLimiterInterface.');
        }
        return $override;
    }

    /** Prefer the trusted proxy attribute; normalize IPv4-mapped IPv6 addresses. */
    private function resolveKey(ServerRequestInterface $request): string
    {
        if ($this->keyResolver !== null) {
            $key = ($this->keyResolver)($request);
            if (!is_string($key) || $key === '') {
                throw new \UnexpectedValueException('Rate limit key resolver must return a non-empty string.');
            }
            return $key;
        }

        $ip = $request->getAttribute('client_ip') ?? $request->getServerParams()['REMOTE_ADDR'] ?? null;
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '0.0.0.0';
        }
        $binary = inet_pton($ip);
        if ($binary === false) {
            return '0.0.0.0';
        }
        if (strlen($binary) === 16 && substr($binary, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $binary = substr($binary, 12);
        }
        return inet_ntop($binary) ?: '0.0.0.0';
    }

    /** Convert the core delay to whole seconds, rounding up (RFC 9110 §10.2.3). */
    private function tooManyRequests(RateLimitResult $result): ResponseInterface
    {
        $milliseconds = $result->retryAfterMilliseconds;
        $seconds = intdiv($milliseconds, 1000) + ($milliseconds % 1000 === 0 ? 0 : 1);
        $response = $this->responseFactory->createResponse(429)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Retry-After', (string) $seconds);

        $body = $response->getBody();
        $remaining = '429 Too Many Requests';
        while ($remaining !== '') {
            $written = $body->write($remaining);
            if ($written <= 0 || $written > strlen($remaining)) {
                throw new \RuntimeException('Could not write the complete rate limit response body.');
            }
            $remaining = substr($remaining, $written);
        }

        return $this->addRateLimitHeaders($response, $result);
    }

    private function addRateLimitHeaders(
        ResponseInterface $response,
        RateLimitResult $result,
    ): ResponseInterface {
        return $response
            ->withHeader('X-RateLimit-Limit', (string) $result->snapshot->limit)
            ->withHeader('X-RateLimit-Remaining', (string) $result->snapshot->remaining);
    }
}
