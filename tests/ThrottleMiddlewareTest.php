<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware\Throttle\Tests;

use Componenta\Http\Middleware\Throttle\ThrottleMiddleware;
use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\RateLimiter;
use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ThrottleMiddlewareTest extends TestCase
{
    public function testMappedAndOrdinaryIpv4ShareQuotaAndDeniedRequestSkipsHandler(): void
    {
        $factory = new Psr17Factory();
        $middleware = new ThrottleMiddleware($this->limiter(), $factory);
        $handler = $this->handler();
        $first = $factory->createServerRequest('GET', '/', ['REMOTE_ADDR' => '192.0.2.1']);
        $second = $factory->createServerRequest('GET', '/', ['REMOTE_ADDR' => '::ffff:c000:201']);
        self::assertSame(204, $middleware->process($first, $handler)->getStatusCode());
        $denied = $middleware->process($second, $handler);
        self::assertSame(429, $denied->getStatusCode());
        self::assertSame('no-store', $denied->getHeaderLine('Cache-Control'));
        self::assertSame('60', $denied->getHeaderLine('Retry-After'));
        self::assertSame('text/plain; charset=utf-8', $denied->getHeaderLine('Content-Type'));
        self::assertSame('1', $denied->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame('0', $denied->getHeaderLine('X-RateLimit-Remaining'));
        self::assertSame('429 Too Many Requests', (string) $denied->getBody());
        self::assertSame(1, $handler->calls);
    }

    public function testIndependentNamedPoliciesDoNotShareQuota(): void
    {
        $factory = new Psr17Factory();
        $backend = $this->backend();
        $handler = $this->handler();
        $a = new ThrottleMiddleware(new RateLimiter('a', new FixedWindowPolicy(1, 60_000), $backend), $factory);
        $b = new ThrottleMiddleware(new RateLimiter('b', new FixedWindowPolicy(1, 60_000), $backend), $factory);
        $request = $factory->createServerRequest('GET', '/', ['REMOTE_ADDR' => '192.0.2.1']);
        self::assertSame(204, $a->process($request, $handler)->getStatusCode());
        self::assertSame(204, $b->process($request, $handler)->getStatusCode());
        self::assertSame(429, $a->process($request, $handler)->getStatusCode());
    }

    public function testLimitedResponseWritesTheEntireBodyToAPartialStream(): void
    {
        $written = '';
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('write')->willReturnCallback(static function (string $content) use (&$written): int {
            $chunk = substr($content, 0, 6);
            $written .= $chunk;
            return strlen($chunk);
        });
        $request = (new Psr17Factory())->createServerRequest('GET', '/');
        $handler = $this->handler();

        $response = $this->deniedMiddleware($stream)->process($request, $handler);

        self::assertSame('429 Too Many Requests', $written);
        self::assertSame(429, $response->getStatusCode());
        self::assertSame(0, $handler->calls);
    }

    public function testLimitedResponseStopsWhenItsStreamCannotMakeProgress(): void
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('write')->willReturn(0);
        $request = (new Psr17Factory())->createServerRequest('GET', '/');

        $this->expectException(\RuntimeException::class);
        $this->deniedMiddleware($stream)->process($request, $this->handler());
    }

    public function testEmptyResolverKeyIsRejected(): void
    {
        $factory = new Psr17Factory();
        $middleware = new ThrottleMiddleware($this->limiter(), $factory, keyResolver: static fn(): string => '');
        $this->expectException(\UnexpectedValueException::class);
        $middleware->process($factory->createServerRequest('GET', '/'), $this->handler());
    }

    public function testRoutePoliciesAndDefaultPolicyAreIndependent(): void
    {
        $factory = new Psr17Factory();
        $backend = $this->backend();
        $policy = new FixedWindowPolicy(1, 60_000);
        $default = new RateLimiter('global', $policy, $backend);
        $a = new RateLimiter('a', $policy, $backend);
        $b = new RateLimiter('b', $policy, $backend);
        $middleware = new ThrottleMiddleware($default, $factory);
        $handler = $this->handler();
        $request = $factory->createServerRequest('GET', '/', ['REMOTE_ADDR' => '192.0.2.1']);
        foreach ([$request, $request->withAttribute(ThrottleMiddleware::ATTR_RATE_LIMIT, $a), $request->withAttribute(ThrottleMiddleware::ATTR_RATE_LIMIT, $b)] as $variant) {
            $response = $middleware->process($variant, $handler);
            self::assertSame(204, $response->getStatusCode());
            self::assertSame('1', $response->getHeaderLine('X-RateLimit-Limit'));
            self::assertSame('0', $response->getHeaderLine('X-RateLimit-Remaining'));
            self::assertSame(429, $middleware->process($variant, $handler)->getStatusCode());
        }
        self::assertSame(3, $handler->calls);
    }

    public static function invalidOverrides(): iterable
    {
        foreach (['bad', ['limit' => 1], [], 1, false, new \stdClass()] as $override) {
            yield [$override];
        }
    }

    #[DataProvider('invalidOverrides')]
    public function testInvalidRouteOverrideDoesNotConsumeQuota(mixed $override): void
    {
        $factory = new Psr17Factory();
        $limiter = $this->limiter();
        $handler = $this->handler();
        $middleware = new ThrottleMiddleware($limiter, $factory);
        $this->expectException(\InvalidArgumentException::class);
        try {
            $middleware->process($factory->createServerRequest('GET', '/')->withAttribute(ThrottleMiddleware::ATTR_RATE_LIMIT, $override), $handler);
        } finally {
            self::assertSame(1, $limiter->inspect('0.0.0.0')->remaining);
            self::assertSame(0, $handler->calls);
        }
    }

    public function testDefaultKeyPrefersTrustedAttributeAndNormalizesIpv6(): void
    {
        $factory = new Psr17Factory();
        $limiter = $this->limiter();
        $request = $factory->createServerRequest('GET', '/', ['REMOTE_ADDR' => '192.0.2.1'])
            ->withAttribute('client_ip', '2001:0db8:0:0:0:0:0:1');
        self::assertSame(204, (new ThrottleMiddleware($limiter, $factory))->process($request, $this->handler())->getStatusCode());
        self::assertSame(0, $limiter->inspect('2001:db8::1')->remaining);
        self::assertSame(1, $limiter->inspect('192.0.2.1')->remaining);
    }

    private function deniedMiddleware(StreamInterface $stream): ThrottleMiddleware
    {
        $response = (new Psr17Factory())->createResponse(429)->withBody($stream);
        $factory = $this->createStub(ResponseFactoryInterface::class);
        $factory->method('createResponse')->willReturn($response);
        $limiter = $this->limiter();
        self::assertTrue($limiter->consume('0.0.0.0')->accepted);

        return new ThrottleMiddleware($limiter, $factory);
    }

    private function backend(): InMemoryBackend
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-01-01T00:00:00+00:00');
            }
        };
        return new InMemoryBackend($clock, maxKeys: 10, maxLogEntries: 10);
    }

    private function limiter(): RateLimiter
    {
        return new RateLimiter('http', new FixedWindowPolicy(1, 60_000), $this->backend());
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public int $calls = 0;
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ++$this->calls;
                return (new Psr17Factory())->createResponse(204);
            }
        };
    }
}
