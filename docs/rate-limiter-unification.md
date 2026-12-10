# Rate limiter unification — design checkpoint

Status: proposed integration; implementation and runtime verification pending.

## Baselines

- HTTP middleware: `d62f8913f4cc66a79125744df41cd5886595385f`.
- Rate limiter main: `29ba06fe1f2d8d50e9bb3113306c61e691f5c4df`.
- Published dependency contract inspected at `componenta/rate-limiter v1.0.0`.

The packages serve different layers. HTTP middleware owns request identity, route policy overrides, handler dispatch and response headers. Rate Limiter owns policy evaluation and the atomic backend contract. The HTTP package currently also owns two fixed-window storage implementations.

## Integration direction

Introduce an opt-in adapter implementing the existing HTTP `RateLimiterInterface::hit()` and accepting the core's public `RateLimitBackendInterface`. Delegate a one-unit charge under a core `FixedWindowPolicy` to that backend. No changes are proposed to the HTTP middleware constructor, existing limiter interface, existing result fields, file/cache limiter constructors, HTTP header contract or storage formats.

Use the published core contract, not its internal classes. The core need not change for this integration. Do not require the core at runtime for existing file/cache consumers: it currently requires 64-bit PHP, whereas the HTTP package declares PHP ^8.4 without a 64-bit constraint. Evaluate an optional Composer suggestion plus a stable development dependency for adapter verification; retain the existing dependency and platform guarantees for users who do not opt in.

## Contract differences to resolve

| HTTP contract | Core contract | Required adapter mapping |
| --- | --- | --- |
| Limit and window supplied per hit | FixedWindowPolicy specifies capacity and window in milliseconds | Validate positive inputs and check conversion before multiplying by 1,000; allow the core to enforce its own policy bounds. |
| Bucket identity includes namespace, key, limit and window | Active key must match its policy fingerprint; identifier length is bounded | Derive a versioned, bounded, unambiguous digest of all four components, so distinct HTTP policies are independent. |
| One request charged | Weighted consumption | Consume one unit. |
| allowed, limit, remaining | accepted and snapshot | Preserve meanings, without inventing allowance or masking backend errors. |
| retryAfter is time until window expiry in seconds even on acceptance | Retry delay is zero on acceptance; snapshot reports recovery time | Use snapshot reset duration for accepted fixed-window requests and the fixed-window denial delay for denied requests; round milliseconds upward with integer arithmetic. |
| Whole-second clock | Core owns authoritative time at millisecond resolution | Document the subsecond difference explicitly; do not imply identical expiry instants when switching storage. |
| RateLimitStorageException | Distinguishes backend and indeterminate-operation failures | Preserve the failure as the previous exception if mapping to the HTTP storage exception. Never turn a runtime failure into an admitted request or retry a potentially committed charge. |

Core fixed-window capacity, timestamp and recovery bounds are additional constraints of the opt-in adapter, not new constraints on the existing HTTP API or implementations.

## Storage and migration

- PSR-16 cache get/set cannot satisfy the core's atomic backend interface. Keep the existing approximate cache adapter separate; do not relabel it as atomic.
- Existing file storage has its own locking, seconds-based expiry, maintenance and on-disk contract. Keep it unchanged in the first integration. A reusable atomic file backend is a separate investigation requiring concurrency, recovery, storage format and compatibility evidence.
- The process-local core in-memory backend is not shared across PHP workers. Use a suitable atomic shared backend for distributed enforcement.
- Switching backends starts independent quota state unless a migration is deliberately designed. No automatic import, reset or silent fallback. Keep legacy and new deployment behavior explicit.
- A dependency on the released core is sufficient for the proposed adapter. No new release, main-branch change, or removal of legacy implementations is required.

## Delivery gate

Confirm the integration boundary before writing new behavior tests. Restore the normal project test environment; verify the bundled TDD instructions and run the existing baseline. Use the existing PHPUnit runner, PHP 8.4/8.5 matrix, lowest/highest stable dependency resolution, static analysis and mutation checks. Record actual RED and GREEN for each new behavior slice and review the public contract and performance independently. A passing lint or static review is not a substitute for runtime evidence.

At this checkpoint the baseline source and published dependency contract were inspected remotely. No local clone or Composer installation was available. No production code, runtime dependency, test or release has been changed. Integration remains open.
