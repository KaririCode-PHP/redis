# ADR-002: A Pure-PHP Core That Speaks RESP Itself

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

The ecosystem reaches Redis through ext-redis today: kariricode/cache
(`RedisAdapter`), kariricode/queue (`RedisDriver`), kariricode/rate-limiter
(`RedisStore`) and kariricode/circuit-breaker (`RedisStateStore`) type-hint
`\Redis`, and kariricode/nosql wraps both phpredis and Predis behind one
connection contract (nosql ADR-003). Each of them repeats the same
translation: `false` plus `getLastError()` into an exception,
`RedisException` into "unavailable", a check that `OPT_SERIALIZER` is off,
`EVALSHA` with an `EVAL` retry on `NOSCRIPT`.

The community study ranked installation among the strongest complaints:
phpredis on Windows (#2345, 38 comments) and on PHP 8.5 release candidates
(#2688), crashes on PHP 8.4 (#2539, #2791, #2630); Relay on Debian bookworm
(#128), on the FrankenPHP ZTS image (#155) and outside PECL (#30); GLIDE
packaging (#217, #152) and its PHP 8.3 floor for class aliases. A native
extension also couples the client's release cycle to the PHP engine's.

### Prior Art

- Predis: pure PHP, installs everywhere Composer runs, and is the client
  redis.io now presents as the recommended PHP client; its performance cost
  comes from its object model per command, not from PHP sockets.
- phpredis and Relay: native speed, native failure modes (segfaults kill a
  worker; a mismatch with the PHP build blocks an upgrade).
- Valkey GLIDE: a Rust core behind a thin binding per language; the core is
  shared, the binding still has to be built for each PHP version.
- hiredis: a protocol reader that is a pure state machine over a buffer,
  reused by bindings with their own I/O.

## Decision

- The package requires PHP 8.4 and nothing native beyond what PHP ships:
  streams for TCP and Unix sockets, ext-openssl only when TLS is used. No
  ext-redis, no Predis, no FFI.
- The client implements RESP2 and RESP3 itself (ADR-004, ADR-005); the parser
  works on offsets in one buffer (`strpos`, `substr`, no per-byte loop), so
  the cost per reply is a few string operations.
- Native acceleration stays possible behind the `Parser` and `Transport`
  ports (ADR-003): a future optional extension, distributed through PIE as a
  prebuilt binary, may implement them. The pure implementation remains the
  reference and the conformance oracle; an accelerator must pass the same
  suite and is never required.
- Consumers that suggest ext-redis today (cache, queue, rate-limiter,
  circuit-breaker, nosql) can move to this package without a new native
  dependency (ADR-024).

## Consequences

### Positive

- `composer require` is the whole installation, on every platform PHP runs.
- A crash in the client is a PHP exception, never a segfault.
- One implementation of errors, prefixes, scripts and replies for the
  ecosystem instead of five translations of ext-redis.

### Negative

- Raw throughput per call is below a native client; the gap is measured, not
  assumed (§13.4), and pipelining (ADR-011) and client-side caching (ADR-017)
  are the levers that matter more than parsing speed.
- No shared-memory cache across PHP-FPM workers (Relay's model) without an
  extension; the client-side cache is per process (ADR-017).

## Alternatives Considered

- **Wrap phpredis and Predis (nosql's model):** keeps their defects and
  their installation burden, and cannot route unknown commands in a cluster
  (nosql ADR-009 withdrew cluster for that reason).
- **Bind Valkey GLIDE's core:** fast and well maintained, but a native build
  per PHP version and platform, which is the complaint this decision answers.
- **FFI over hiredis:** FFI is often disabled in production (`ffi.enable`),
  and hiredis brings no cluster or Sentinel logic.

## References

- Community study (SPEC-001 §1): phpredis #2345, #2688, #2539, #2791,
  #2630; Relay #128, #155, #30; GLIDE #217, #152.
- redis.io "PHP client for Redis" (Predis as the recommended client);
  ADR-003; ADR-004; ADR-024; KaririCode Spec 4.6.2 §1.1 (zero runtime
  dependencies), §13.4.
