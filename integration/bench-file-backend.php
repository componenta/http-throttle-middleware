<?php

declare(strict_types=1);

use Componenta\Http\Middleware\Throttle\FileRateLimiter;
use Componenta\RateLimiter\Backend\FileBackend;
use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\RateLimiter;
use Psr\Clock\ClockInterface;

/**
 * Compare equivalent public fixed-window single-unit operations in separate
 * processes on the same host and filesystem. No migration or internal hooks.
 * Each timed path has warmup and verifies the decision and remaining quota.
 */
if (($argv[1] ?? null) === '--worker') {
    $revision = $argv[2] ?? throw new InvalidArgumentException('Missing revision label.');
    $root = $argv[3] ?? throw new InvalidArgumentException('Missing checkout.');
    $loader = require $root . '/vendor/autoload.php';
    if ($revision === 'previous') {
        $core = $argv[4] ?? throw new InvalidArgumentException('Missing reference core checkout.');
        $source = realpath($core . '/src');
        if ($source === false) {
            throw new RuntimeException('Reference core source does not exist.');
        }
        $loader->setPsr4('Componenta\\RateLimiter\\', $source);
        if ((new ReflectionClass(FileBackend::class))->getFileName() !== $source . '/Backend/FileBackend.php'
            || (new ReflectionClass(RateLimiter::class))->getFileName() !== $source . '/RateLimiter.php') {
            throw new RuntimeException('Reference core source was not selected.');
        }
    }

    $directory = sys_get_temp_dir() . '/componenta-file-bench-' . bin2hex(random_bytes(16));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Cannot create isolated benchmark directory.');
    }

    try {
        $warmup = 100;
        $iterations = 2000;
        $capacity = $warmup + $iterations + 1;
        if ($revision === 'baseline') {
            $limiter = new FileRateLimiter($directory, static fn (): int => 100);
            $allow = static function () use ($limiter, $capacity): array {
                $result = $limiter->hit('allowed', $capacity, 60);
                return [$result->allowed, $result->remaining];
            };
            $deny = static function () use ($limiter): array {
                $result = $limiter->hit('denied', 1, 60);
                return [$result->allowed, $result->remaining];
            };
        } elseif ($revision === 'current' || $revision === 'previous') {
            $clock = new class implements ClockInterface {
                private readonly DateTimeImmutable $instant;
                public function __construct() { $this->instant = new DateTimeImmutable('@100'); }
                public function now(): DateTimeImmutable { return $this->instant; }
            };
            $backend = new FileBackend($directory, $clock);
            $allowed = new RateLimiter('allowed', new FixedWindowPolicy($capacity, 60_000), $backend);
            $denied = new RateLimiter('denied', new FixedWindowPolicy(1, 60_000), $backend);
            $allow = static function () use ($allowed): array {
                $result = $allowed->consume('allowed');
                return [$result->accepted, $result->snapshot->remaining];
            };
            $deny = static function () use ($denied): array {
                $result = $denied->consume('denied');
                return [$result->accepted, $result->snapshot->remaining];
            };
        } else {
            throw new InvalidArgumentException('Invalid revision label.');
        }
        if ($deny() !== [true, 0]) {
            throw new RuntimeException('Cannot seed the denied path.');
        }
        $operations = ['allow' => $allow, 'deny' => $deny];
        if ($revision === 'current') {
            // Compare the same exhausted bucket through both public seams.
            // Prepare identifiers and policy outside the measured region.
            $deniedKey = BucketKey::from('denied', 'denied');
            $deniedPolicy = new FixedWindowPolicy(1, 60_000);
            $memory = new InMemoryBackend($clock, maxKeys: 10, maxLogEntries: 10);
            $memoryLimiter = new RateLimiter('denied', $deniedPolicy, $memory);
            $seed = $memoryLimiter->consume('denied');
            if (!$seed->accepted || $seed->snapshot->remaining !== 0) {
                throw new RuntimeException('Cannot seed the memory reference.');
            }
            $operations['deny-file-direct'] = static function () use ($backend, $deniedKey, $deniedPolicy): array {
                $result = $backend->consume($deniedKey, $deniedPolicy, 1);
                return [$result->accepted, $result->snapshot->remaining];
            };
            $operations['deny-memory-limiter'] = static function () use ($memoryLimiter): array {
                $result = $memoryLimiter->consume('denied');
                return [$result->accepted, $result->snapshot->remaining];
            };
            $operations['deny-memory-direct'] = static function () use ($memory, $deniedKey, $deniedPolicy): array {
                $result = $memory->consume($deniedKey, $deniedPolicy, 1);
                return [$result->accepted, $result->snapshot->remaining];
            };
        }
        $measurements = [];
        foreach ($operations as $path => $operation) {
            for ($i = -$warmup; $i < $iterations; ++$i) {
                if ($i === 0) {
                    $start = hrtime(true);
                }
                $result = $operation();
                $expected = $path === 'allow' ? [true, $iterations - $i] : [false, 0];
                if ($result !== $expected) {
                    throw new RuntimeException('Unexpected quota during benchmark.');
                }
            }
            $measurements[$path] = (hrtime(true) - $start) / $iterations / 1000;
        }
        echo json_encode($measurements, JSON_THROW_ON_ERROR), PHP_EOL;
    } finally {
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
    exit(0);
}

$baseline = $argv[1] ?? throw new InvalidArgumentException('Pass the baseline checkout path.');
$current = $argv[2] ?? dirname(__DIR__);
$roots = ['baseline' => $baseline, 'current' => $current];
$reference = $argv[3] ?? throw new InvalidArgumentException('Pass the reference core checkout path.');
$roots['previous'] = $current;
$samples = array_fill_keys(array_keys($roots), []);

for ($round = 0; $round < 5; ++$round) {
    $order = array_keys($roots);
    // Rotate and reverse order to reduce systematic warmup and drift effects.
    $offset = $round % count($order);
    $order = [...array_slice($order, $offset), ...array_slice($order, 0, $offset)];
    if ($round % 2 === 1) {
        $order = array_reverse($order);
    }
    foreach ($order as $revision) {
        $process = proc_open([PHP_BINARY, __FILE__, '--worker', $revision, $roots[$revision], $reference], [
            1 => ['pipe', 'w'],
            2 => STDERR,
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start benchmark worker.');
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $output === false) {
            throw new RuntimeException('Benchmark worker failed.');
        }
        $measurements = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $paths = $revision === 'current'
            ? ['allow', 'deny', 'deny-file-direct', 'deny-memory-limiter', 'deny-memory-direct']
            : ['allow', 'deny'];
        foreach ($paths as $path) {
            if (!isset($measurements[$path]) || !is_numeric($measurements[$path]) || $measurements[$path] <= 0) {
                throw new RuntimeException('Invalid benchmark sample.');
            }
            $samples[$revision][$path][] = $measurements[$path];
        }
    }
}

echo "Paired fixed-window file benchmark (median of 5 fresh workers; microseconds/operation)\n";
foreach (['allow', 'deny'] as $path) {
    $before = $samples['baseline'][$path];
    $after = $samples['current'][$path];
    sort($before, SORT_NUMERIC);
    sort($after, SORT_NUMERIC);
    $previous = $samples['previous'][$path];
    sort($previous, SORT_NUMERIC);
    printf("%-5s baseline %.3f us previous-core %.3f us current %.3f us legacy speedup %.3fx core speedup %.3fx\n",
        $path, $before[2], $previous[2], $after[2], $before[2] / $after[2], $previous[2] / $after[2]);
}

echo "Denial attribution (current core; public APIs, frozen clock, medians in us/operation)\n";
foreach (['deny', 'deny-file-direct', 'deny-memory-limiter', 'deny-memory-direct'] as $path) {
    $values = $samples['current'][$path];
    sort($values, SORT_NUMERIC);
    printf("%-22s %.3f us\n", $path, $values[2]);
}
