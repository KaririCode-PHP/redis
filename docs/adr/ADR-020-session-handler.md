# ADR-020: A Session Handler That Locks Only Writers, Waits a Bounded Time and Always Releases

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Session locking is the single most voted open request of phpredis: a session
handler with Sentinel support (#1862, 30 votes), next to locking threads that
span a decade (#37, 35 comments; #1422; #2382; #2664). Magento shows the
consequence at scale: its Redis session handler takes the lock on every
request, including `GET`s, which serializes parallel GraphQL requests of one
customer (magento2 #34758); Adobe's knowledge base recommends turning locking
off as the workaround, an inverted `disable_locking` flag once caused
slowdowns and timeouts, and a later pull request added connection retries to
the handler (#38729).

PHP reads the session when it starts and writes it when the request ends;
it never says in advance whether the request will write. A handler that
locks at read time serializes every request of a session; one that never
locks lets parallel writers overwrite each other.

### Prior Art

- PHP's `SessionHandlerInterface`, `SessionUpdateTimestampHandlerInterface`
  (`validateId`, `updateTimestamp` for lazy writes) and the
  `read_and_close` option of `session_start()`.
- phpredis's handler: pessimistic lock at read with `lock_retries` and
  `lock_wait_time`; Symfony's `RedisSessionHandler`: no lock.

## Decision

- **`RedisSessionHandler`** implements `SessionHandlerInterface` and
  `SessionUpdateTimestampHandlerInterface` on top of the client, so it works
  on standalone, Sentinel and cluster deployments alike (cluster keys use the
  session ID as hash tag for the data, lock and version keys).
- **Locking modes**, chosen by configuration:

  | Mode | Read | Write | Use |
  | --- | --- | --- | --- |
  | `Optimistic` (default) | no lock; remembers the version read | writes only if the version is unchanged (`ConditionalWrite`, ADR-019), else reports a `SessionConflict` event and keeps the newer data | most applications |
  | `Pessimistic` | lock with bounded wait (default 2 s) and TTL (default 30 s) | writes, then releases by token | flows that must serialize |
  | `None` | no lock | last write wins | read-heavy, idempotent sessions |

- **Writers only.** `Pessimistic` takes the lock at read only for requests the
  application marks as writers (`$handler->expectWrite()` before
  `session_start()`, or a route attribute in the framework integration);
  other requests read without locking. A request that ends without a lock
  never blocks another.
- **Always released.** The lock is released by token in `close()` and, as a
  fallback, by its TTL; a lock whose owner died expires instead of blocking
  the session until manual cleanup. A wait that exceeds its bound returns
  `SessionLock::gaveUp()` and the request proceeds read-only (logged), or
  fails with RD_4690 when configured to require the lock.
- **Lazy writes.** An unchanged session only refreshes its TTL
  (`updateTimestamp`), so most requests send one `EXPIRE`, not a full write.
- **Values pass through a codec** (ADR-015) only if configured; by default
  the handler stores PHP's own serialized session string as bytes.

## Consequences

### Positive

- Parallel reads of one session never wait, the Magento failure mode; writers
  are protected without a global lock.

### Negative

- Optimistic mode can discard a concurrent write; it reports every conflict,
  and applications that cannot accept that use `Pessimistic` for the routes
  that write.

## Alternatives Considered

- **Pessimistic lock on every read (phpredis, Magento):** the failure this
  decision answers.
- **No locking (Symfony's handler):** silent lost updates for the flows that
  need serialization.

## References

- phpredis #1862, #37, #1422, #2382, #2664; magento/magento2 #34758, PR
  #38729; Adobe Commerce knowledge base "Redis issue delays Magento admin
  login or checkout" (SPEC-001 §1).
- PHP manual: `SessionHandlerInterface`,
  `SessionUpdateTimestampHandlerInterface`, `session_start()`
  (`read_and_close`); ADR-014; ADR-015; ADR-019.
