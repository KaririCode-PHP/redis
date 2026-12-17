# ADR-019: Compare-and-Set Without Lua Where the Server Has It; Locks and Leases on Top

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Every lock, lease and optimistic update in PHP applications runs a Lua
script today, because the server had no conditional delete or set: the
kariricode/circuit-breaker `RedisStateStore` compares versions in Lua, the
kariricode/rate-limiter algorithms are Lua scripts, and Laravel's and
Symfony's locks release with a "delete if the value is mine" script. Scripts
work, but they are blocked by some managed-service ACLs, they need `EVALSHA`
with a `NOSCRIPT` fallback after every restart or failover, and in a cluster
their keys must share one slot.

The servers now ship the primitives, with differences the catalog records
(ADR-006):

| Primitive | Redis | Valkey |
| --- | --- | --- |
| `SET key value IFEQ old` | 8.4 | 8.1 |
| `SET ... IFNE` | 8.4 | 9.2 |
| `SET ... IFDEQ digest`, `IFDNE digest` (XXH3 of the value) | 8.4 | — |
| `DIGEST key` | 8.4 | — |
| `DELIFEQ key value` | — | 9.0 |
| `DELEX key IFEQ|IFNE value` | 8.4 (condition optional, also `IFDEQ`/`IFDNE`) | 9.2 (condition required) |
| `EXEC IFEQ|IFNE|NX|XX` (conditional transaction) | — | 9.2 |

The community study found no direct request for compare-and-set without Lua
(the opportunity is technical, not demanded), but lock release is at the
center of the session-locking complaints (ADR-020), where a lock that is
never released blocks every later request of the session.

### Prior Art

- The Redlock and single-instance lock patterns in redis.io's distributed
  locks page: a random token per owner, `SET NX PX`, release only if the token
  matches.
- Symfony Lock and Laravel's cache locks release with a compare-and-delete
  Lua script.

## Decision

- **`ConditionalWrite` commands** in the client: `setIfEquals`,
  `setIfNotEquals`, `deleteIfEquals`, with `IfDigest` variants where the
  server supports digests. Each picks, per node, the native command the
  server has (from the catalog, the server family and version reported by
  `HELLO`), and otherwise a bundled Lua script with identical semantics, run
  through the script helper (`EVALSHA`, `EVAL` on `NOSCRIPT`). The result is a
  `ConditionalWrite` value (ADR-014), never an exception for "condition not
  met".
- **`Lock`** (token, TTL, owner name): `acquire(Deadline)` with `SET NX PX`
  and bounded polling with jitter, `release()` through `deleteIfEquals` on the
  token, `extend()` through `setIfEquals` with a new expiry (`SET ... IFEQ ...
  PX`). Results are `LockAcquisition` values. A lock is single-instance;
  Redlock across independent primaries is out of scope, as its safety depends
  on timing assumptions that the application must accept knowingly.
- **`Lease`**: a lock with automatic extension driven by the caller's loop
  (no background timer in PHP-FPM), reporting when it was lost.
- **Capability checks** are explicit: `$client->capabilities()->has(
  Capability::SetIfEquals)` answers from the connected server, so a component
  such as the circuit breaker can choose its algorithm once.

## Consequences

### Positive

- Locks and leases work where scripts are denied, with one round trip and no
  script cache to reload after a failover.
- The same API on old and new servers; only the wire command changes.

### Negative

- Two implementations per primitive (native and Lua) to keep equivalent; the
  conformance suite runs both against each server of the matrix.

## Alternatives Considered

- **Lua only:** works everywhere scripts are allowed, and leaves the new
  server features unused.
- **Native only:** fails on the servers most applications run today
  (Redis 7.x, Valkey 8.0).

## References

- `redis/redis` 8.12.2 `src/commands/set.json` (history 8.4.0), `delex.json`,
  `digest.json`; `valkey-io/valkey` 9.2.2 `set.json` (8.1.0, 9.2.0),
  `delifeq.json`, `delex.json`, `exec.json` (9.2.0).
- redis.io "Distributed locks with Redis"; kariricode/circuit-breaker
  `RedisStateStore`; kariricode/rate-limiter `RedisStore`; ADR-006; ADR-014;
  ADR-020.
