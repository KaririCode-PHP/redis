# ADR-017: Client-Side Caching Over RESP3 Tracking, Opt-in and Flushed on Any Doubt

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Server-assisted client-side caching (Redis 6.0) removes the network round
trip for hot keys while the server tells the client when a key changes.
Among the seven PHP clients only Relay uses it, and Relay limits itself to
16 MB of memory an hour after start without a license key; the open phpredis
request for it (#2436) cites Relay as the only option.

PHP's process model bounds the benefit: under PHP-FPM a request starts with
an empty process-local cache unless the connection and its cache survive
between requests (persistent connections in the same worker), and in worker
runtimes (RoadRunner, FrankenPHP, Swoole) the cache lives as long as the
worker.

### Prior Art

- redis.io "Client-side caching reference": `CLIENT TRACKING ON` with the
  default mode (the server remembers keys the connection read), `OPTIN` (cache
  only reads preceded by `CLIENT CACHING yes`), `OPTOUT`, `BCAST` with
  prefixes, `NOLOOP`; invalidations arrive as RESP3 pushes on the same
  connection or through `REDIRECT` to another connection; a `null`
  invalidation means `FLUSHALL`/`FLUSHDB`; a client must flush its local
  cache when it loses the invalidation connection, should ping it
  periodically, should cap entries with a maximum TTL, and must handle the
  race where an invalidation arrives while a read is in flight.
- rueidis and Lettuce implement it over RESP3 on one connection; Relay keeps
  the cache in shared memory across PHP-FPM workers.

## Decision

- **Opt-in, RESP3 only.** `ClientSideCache` is enabled per client with a
  capacity (entries and bytes), a maximum TTL (60 s by default) and a mode:
  `Default` (track what this connection reads) or `OptIn` (only reads through
  `$cache->get()`), with optional `BCAST` prefixes. Without RESP3 the option
  is a configuration error (RD_4604).
- **Same connection, no `REDIRECT`.** Invalidations arrive on the connection
  that read the key, so there is no window between two connections (the race
  the reference describes for the two-connection mode).
- **In-flight race.** A read registers a pending marker for its key before it
  is sent; an invalidation for the key while the marker is pending discards
  the reply instead of caching it.
- **Flush on any doubt**: connection closed, poisoned or reset (ADR-008), a
  `null` invalidation, a failover or topology change (ADR-010), a handshake
  replay, and the end of the maximum TTL. The local cache never outlives the
  connection that tracks it.
- **Only cacheable commands**: the read-only, deterministic commands of the
  catalog (no `nondeterministic_output` tip), keyed by command name and
  arguments; the first release caches `GET`, `MGET` (per key), `HGET`,
  `HGETALL`, `HMGET`, `SMEMBERS`, `SISMEMBER`, `EXISTS`, `STRLEN` and
  `ZSCORE`.
- **Observability**: hits, misses, invalidations and flushes are counted and
  exposed through events (ADR-023); they are the evidence that the cache
  pays for itself.
- A cache shared across PHP-FPM workers (APCu or shared memory, Relay's model)
  is out of scope for 1.0: without a process that keeps the tracking
  connection open, invalidations cannot be guaranteed.

## Consequences

### Positive

- Worker runtimes get sub-microsecond reads of hot keys with server-driven
  invalidation, without a license or extension.

### Negative

- Under PHP-FPM without persistent connections the cache rarely helps; the
  documentation says so instead of promising a speed-up.

## Alternatives Considered

- **Two-connection mode with `REDIRECT` (RESP2 compatible):** needs the race
  handling the reference describes and a second connection per client.
- **TTL-only local cache without tracking:** serves stale data for up to the
  TTL after every write.

## References

- phpredis #2436; Relay configuration documentation (16 MB without a
  license) (SPEC-001 §1).
- redis.io "Client-side caching reference" ("Two connections mode",
  "Opt-in caching", "Broadcasting mode", "Avoiding race conditions", "What to
  do when losing connection with the server", "Other hints"); ADR-004;
  ADR-008; ADR-010; ADR-023.
