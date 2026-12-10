# Rate limiter unification

Status: breaking consolidation approved; implementation in progress. No release authorized.

## Target ownership

- `componenta/rate-limiter` owns the only public limiter and backend contracts, policy evaluation, results and failure types.
- HTTP Throttle consumes a configured core `RateLimiterInterface`. It owns only HTTP request identity, route selection and HTTP response mapping. No legacy limiter interfaces, result classes, policy arithmetic or storage adapters remain in HTTP after migration.
- Route middleware supplies a configured core limiter as the `rate_limit` request attribute; the default is the constructor-supplied limiter. Separate quota domains are configured using core namespaces. HTTP requests consume one unit. Invalid route configuration and core errors propagate without invoking the downstream handler.
- Core milliseconds are converted to HTTP Retry-After seconds by upward integer rounding. Quota headers come from the core snapshot.
- Redis remains an atomic core backend. The old PSR-16 implementation cannot provide the atomic backend guarantee and is not retained.
- The local file storage capability is implemented as `Componenta\RateLimiter\Backend\FileBackend` in the [core unification branch](https://github.com/componenta/rate-limiter/tree/refactor/unify-throttle-rate-limiter), reusing the existing fixed-window transition engine. Persistent quota, expiry, maintenance and cross-process tests pass on the tested core revision. Full final mutation and failure-path verification remain open. It is not available in the currently published core v1.0.0; no package release or dev dependency is introduced here.
- A required core dependency is permitted; its 64-bit platform requirement applies. Existing HTTP constructor signatures and storage formats are not compatibility requirements. No silent fallback, reset of active quota, or blind retry of indeterminate operations.

## Verification

Public seams: HTTP middleware `process()` with real configured core limiters (admission, headers, route isolation, rejected handler dispatch, error propagation; does not establish backend concurrency); core backend operations (storage correctness, independent backend conformance and concurrency; do not establish HTTP behavior).

Keep the established PHPUnit runner, PHP 8.4/8.5 matrix, stable dependency policy and mutation thresholds. Move relevant file-storage behavior coverage to the backend owner; do not retain or migrate tests for a deliberately removed non-atomic cache contract. No main-branch integration or package releases during unification.

The branch-specific `file-backend-integration` job in Quality CI uses an isolated Composer manifest and the exact unreleased core revision `1b0b0d43d8ce6b425286fc86b0d0beac0da2505d` to exercise the real FileBackend through HTTP. The production Composer manifest and stable-dependency quality workflow remain unchanged. The integration manifest and lock are generated in the runner, not shipped or published.

The PHP 8.5 integration job also measures the previous HTTP file limiter and the consolidated core file limiter under identical one-unit fixed-window workloads on the same runner. The five paired fresh-process medians are informational; each worker checks all decisions and quota balances. This is not a storage durability or cross-platform benchmark.

The lstat-based metadata probe experiment was rejected (12 warnings on ordinary absent files and no material denial-path improvement). The next experiment only reorders regular-file/existence checks without changing the validation contract. The benchmark includes the verified pre-optimization core revision `b01d06fbc17425ace58a255cd0602b0f6641959c` on the same runner to distinguish incremental effects from host variance.

The shared locked-operation refactor removes per-request closures and redundant path-prefix assembly. Recheck all file-backend operations against the previous verified revision and the legacy HTTP benchmark; retain the refactor only with unchanged correctness and no material regression.

## Control audit checkpoint (2026-12-10)

- Core `1b0b0d43d8ce6b425286fc86b0d0beac0da2505d`: [CI](https://github.com/componenta/rate-limiter/actions/runs/48578878470), PHP 8.4 and 8.5 Linux: 82 tests, 567,962 assertions, 97.4% total coverage; Windows PHP 8.5: 24 file-backend tests, 182 assertions, no skips. PHPStan reports no errors. The previous Windows job failed only because of a forced symbolic-link test skip; the current test runs on both operating systems. Full mutation score on this revision remains pending.
- Earlier core `c8a7c39b21f93a8cd8097a0e375dccab4d9c8cd4`: [full mutation run](https://github.com/componenta/rate-limiter/actions/runs/48568873099), 94.20% (1,603 generated mutations; 65 untested, 28 uncovered, 22 timed out, 1,488 tested). This is historical evidence, not the current score.
- HTTP branch: previous [integration CI](https://github.com/componenta/http-throttle-middleware/actions/runs/48573851410) passed all seven jobs; the new job pins the cross-platform verified core above. Production Composer manifests remain unchanged.
- The denial-path regression relative to the legacy file limiter is not closed. A local PHP 8.4 filesystem microbenchmark suggested less than 1 us improvement from retaining the realpath cache on reads; this optimization is not adopted because it would change cache-invalidation behavior. The integration benchmark now compares direct backend calls with the complete limiter and memory reference to attribute the remaining overhead. No readiness claim is based on microbenchmarks alone.

## Completed attribution and current mutation evidence

- Exact core `1b0b0d43d8ce6b425286fc86b0d0beac0da2505d`: the [completed mutation job](https://github.com/componenta/rate-limiter/actions/runs/48578878470/job/149266783442) executed 82 tests / 567,962 assertions and generated 1,604 mutations (1,493 tested, 61 untested, 28 uncovered, 22 timed out). Pest reported 94.45%; the strict all-generated ratio, counting every non-tested mutation against the score, is 1,493/1,604 = 93.08%. Timeouts are not counted as kills. All four core CI jobs passed.
- The [completed HTTP integration run](https://github.com/componenta/http-throttle-middleware/actions/runs/48579615058/job/149269426030) at `776489c399d851458244f94f59f61a6d7a58f922` passed. Same-runner fixed-window medians (legacy / previous core / current core), in microseconds per operation: allow 319.687 / 312.117 / 283.677; deny 20.720 / 28.869 / 28.634. Current allowed requests are 11.26% faster than the legacy baseline; denial latency is 38.20% higher. Current denial attribution: direct file backend 27.942, complete file limiter 28.634, direct memory backend 1.627, complete memory limiter 2.305. These are isolated public-seam measurements, not additive profiling or end-to-end request SLAs. The remaining overhead is predominantly in the file backend path.
- A local PHP 8.4.24 exploratory experiment compared bounded `file_get_contents` against `fopen('rb')` / bounded `fread` / `fclose` on a private regular file containing one valid-sized record. Each of seven alternating rounds used 500 warmup reads and 10,000 timed reads with exact data equality checked. Median 2.690 vs 2.630 microseconds; the small difference and overlapping round ranges do not establish a meaningful backend improvement. No production change was made. This experiment excludes locking, path checks, quota parsing and concurrency; it is not acceptance evidence.

Keep the current metadata checks, lock discipline, bounded reads, and fail-closed persistence behavior. The denial regression remains open; do not remove validations or reuse stale filesystem metadata to meet a timing target. No main-branch integration or release is authorized.
