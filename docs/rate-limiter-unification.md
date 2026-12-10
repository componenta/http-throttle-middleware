# Rate limiter unification

Status: breaking consolidation approved; implementation in progress. No release authorized.

## Target ownership

- `componenta/rate-limiter` owns the only public limiter and backend contracts, policy evaluation, results and failure types.
- HTTP Throttle consumes a configured core `RateLimiterInterface`. It owns only HTTP request identity, route selection and HTTP response mapping. No legacy limiter interfaces, result classes, policy arithmetic or storage adapters remain in HTTP after migration.
- Route middleware supplies a configured core limiter as the `rate_limit` request attribute; the default is the constructor-supplied limiter. Separate quota domains are configured using core namespaces. HTTP requests consume one unit. Invalid route configuration and core errors propagate without invoking the downstream handler.
- Core milliseconds are converted to HTTP Retry-After seconds by upward integer rounding. Quota headers come from the core snapshot.
- Redis remains an atomic core backend. The old PSR-16 implementation cannot provide the atomic backend guarantee and is not retained.
- The existing local file storage capability must be migrated to an atomic core backend before the consolidated work is considered complete. It should reuse the core transition logic and be verified independently for persistence, concurrency, clock behavior, expiry, failure and maintenance. Do not copy quota algorithms.
- A required core dependency is permitted; its 64-bit platform requirement applies. Existing HTTP constructor signatures and storage formats are not compatibility requirements. No silent fallback, reset of active quota, or blind retry of indeterminate operations.

## Verification

Public seams: HTTP middleware `process()` with real configured core limiters (admission, headers, route isolation, rejected handler dispatch, error propagation; does not establish backend concurrency); core backend operations (storage correctness, independent backend conformance and concurrency; do not establish HTTP behavior).

Keep the established PHPUnit runner, PHP 8.4/8.5 matrix, stable dependency policy and mutation thresholds. Move relevant file-storage behavior coverage to the backend owner; do not retain or migrate tests for a deliberately removed non-atomic cache contract. No main-branch integration or package releases during unification.
