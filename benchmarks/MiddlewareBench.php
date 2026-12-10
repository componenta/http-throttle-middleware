<?php

declare(strict_types=1);

namespace Componenta\Http\Middleware\Throttle\Benchmarks;

use Componenta\Http\Middleware\Throttle\ThrottleMiddleware;
use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\RateLimiter;
use DateTimeImmutable;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhpBench\Attributes as Bench;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Bench\BeforeMethods('setUp')]
#[Bench\Iterations(5)]
final class MiddlewareBench
{
    private ThrottleMiddleware $middleware;
    private ThrottleMiddleware $denied;
    private ServerRequestInterface $request;
    private RequestHandlerInterface $handler;

    public function setUp(): void
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-01-01T00:00:00+00:00');
            }
        };
        $backend = new InMemoryBackend($clock, maxKeys: 10, maxLogEntries: 10);
        $allowed = new RateLimiter('allowed', new FixedWindowPolicy(1_000_000_000, 60_000), $backend);
        $denied = new RateLimiter('denied', new FixedWindowPolicy(1, 60_000), $backend);
        $denied->consume('192.0.2.10');
        $factory = new Psr17Factory();
        $this->request = $factory->createServerRequest('GET', '/', ['REMOTE_ADDR' => '192.0.2.10']);
        $this->handler = new class($factory->createResponse(204)) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response) {}
            public function handle(ServerRequestInterface $request): ResponseInterface { return $this->response; }
        };
        $this->middleware = new ThrottleMiddleware($allowed, $factory);
        $this->denied = new ThrottleMiddleware($denied, $factory);
    }

    #[Bench\Revs(1000)]
    public function benchMiddlewareAllowed(): void { $this->middleware->process($this->request, $this->handler); }
    #[Bench\Revs(1000)]
    public function benchMiddlewareDenied(): void { $this->denied->process($this->request, $this->handler); }
}
