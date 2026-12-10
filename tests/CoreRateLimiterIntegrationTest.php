<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware\Throttle\Tests;

use Componenta\Http\Middleware\Throttle\ThrottleMiddleware;
use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\RateLimiter;
use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CoreRateLimiterIntegrationTest extends TestCase
{
    public function testConfiguredCoreLimiterEnforcesQuotaAndRoundsRetryDelayUp(): void
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-01-01T00:00:00.123+00:00');
            }
        };
        $backend = new InMemoryBackend($clock, maxKeys: 10, maxLogEntries: 10);
        $limiter = new RateLimiter('http', new FixedWindowPolicy(1, 1001), $backend);
        $factory = new Psr17Factory();
        $middleware = new ThrottleMiddleware($limiter, $factory);
        $request = $factory->createServerRequest('GET', '/', ['REMOTE_ADDR' => '192.0.2.1']);
        $handler = new class implements RequestHandlerInterface {
            public int $calls = 0;
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ++$this->calls;
                return (new Psr17Factory())->createResponse(204);
            }
        };

        $accepted = $middleware->process($request, $handler);
        self::assertSame(204, $accepted->getStatusCode());
        self::assertSame('1', $accepted->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame('0', $accepted->getHeaderLine('X-RateLimit-Remaining'));
        $denied = $middleware->process($request, $handler);
        self::assertSame(429, $denied->getStatusCode());
        self::assertSame('2', $denied->getHeaderLine('Retry-After'));
        self::assertSame('0', $denied->getHeaderLine('X-RateLimit-Remaining'));
        self::assertSame('no-store', $denied->getHeaderLine('Cache-Control'));
        self::assertSame(1, $handler->calls);
    }
}
