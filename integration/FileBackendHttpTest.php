<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware\Throttle\Integration;

use Componenta\Http\Middleware\Throttle\ThrottleMiddleware;
use Componenta\RateLimiter\Backend\FileBackend;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\RateLimiter;
use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use FilesystemIterator;
use RuntimeException;

final class FileBackendHttpTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/componenta-throttle-integration-' . bin2hex(random_bytes(16));
        if (!mkdir($this->directory, 0700)) {
            throw new RuntimeException('Cannot create isolated file backend directory.');
        }
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testPersistentQuotaAndRouteIsolationAtMillisecondBoundary(): void
    {
        $clock = new class implements ClockInterface {
            public DateTimeImmutable $instant;

            public function now(): DateTimeImmutable
            {
                return $this->instant;
            }
        };
        $clock->instant = new DateTimeImmutable('2026-01-01T00:00:00.123+00:00');
        $policy = new FixedWindowPolicy(1, 1001);
        $factory = new Psr17Factory();
        $newLimiter = fn (string $namespace): RateLimiter => new RateLimiter(
            $namespace, $policy, new FileBackend($this->directory, $clock),
        );
        $first = new ThrottleMiddleware($newLimiter('default'), $factory);
        $reopened = new ThrottleMiddleware($newLimiter('default'), $factory);
        $handler = new class implements RequestHandlerInterface {
            public int $calls = 0;
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ++$this->calls;
                return (new Psr17Factory())->createResponse(204);
            }
        };

        $request = $factory->createServerRequest('GET', '/', ['REMOTE_ADDR' => '192.0.2.1']);
        $allowed = $first->process($request, $handler);
        self::assertSame(204, $allowed->getStatusCode());
        self::assertSame('1', $allowed->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame('0', $allowed->getHeaderLine('X-RateLimit-Remaining'));

        $denied = $reopened->process($request, $handler);
        self::assertSame(429, $denied->getStatusCode());
        self::assertSame('2', $denied->getHeaderLine('Retry-After'));
        self::assertSame('0', $denied->getHeaderLine('X-RateLimit-Remaining'));
        self::assertSame('no-store', $denied->getHeaderLine('Cache-Control'));
        self::assertSame('429 Too Many Requests', (string) $denied->getBody());
        self::assertSame(1, $handler->calls);

        $route = $request->withAttribute(ThrottleMiddleware::ATTR_RATE_LIMIT, $newLimiter('login'));
        self::assertSame(204, $reopened->process($route, $handler)->getStatusCode());
        self::assertSame(429, $first->process($request, $handler)->getStatusCode());
        self::assertSame(429, $reopened->process($route, $handler)->getStatusCode());

        $clock->instant = new DateTimeImmutable('2026-01-01T00:00:01.123+00:00');
        $early = $first->process($request, $handler);
        self::assertSame(429, $early->getStatusCode());
        self::assertSame('1', $early->getHeaderLine('Retry-After'));
        self::assertSame(2, $handler->calls);

        $clock->instant = new DateTimeImmutable('2026-01-01T00:00:01.124+00:00');
        self::assertSame(204, $reopened->process($request, $handler)->getStatusCode());
        self::assertSame(204, $first->process($route, $handler)->getStatusCode());
        self::assertSame(4, $handler->calls);
    }
}
