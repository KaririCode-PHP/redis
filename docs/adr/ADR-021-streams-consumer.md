# ADR-021: A Streams Consumer for Reliable Queues

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Redis queues in PHP are mostly lists with Lua (kariricode/queue's
`RedisDriver` uses sorted sets, hashes, lists and `MULTI`; Laravel's queue
uses lists and Lua), which lose a job when a worker dies between pop and
acknowledgement unless the driver adds its own reserved set. Streams with
consumer groups have acknowledgements and a pending-entries list in the
server, and the servers keep adding what a queue needs:

| Feature | Redis | Valkey |
| --- | --- | --- |
| `XAUTOCLAIM` (claim idle entries in one call) | 6.2 | 6.2 |
| `XADD` `KEEPREF`/`DELREF`/`ACKED`, `XACKDEL`, `XDELEX` | 8.2 | `XACKDEL`, `XDELEX` 9.2 |
| `XREADGROUP ... CLAIM` (read new and idle entries together) | 8.4 | — |
| idempotent `XADD` (`IDMP`, `IDMPAUTO`) | 8.6 | — |
| `XNACK` | 8.8 | — |
| `MAXCOUNT`, `MAXSIZE` on `XREAD`/`XREADGROUP` | 8.10 | — |

Symfony Messenger's Redis transport shows the cost of doing it by hand: it
added keepalive with `XCLAIM` in 7.3, cluster discovery in 8.1, and still
redelivers after a default `redeliver_timeout` of 3,600 seconds.

### Prior Art

- redis.io Streams documentation: consumer groups, `XPENDING`, `XCLAIM`,
  `XAUTOCLAIM`, the delivery counter and dead-letter handling by the
  application.
- Symfony Messenger `Transport/Connection.php` (keepalive, claim interval).

## Decision

- **`StreamConsumer`** (stream, group, consumer name, block time, batch
  size, minimum idle time to claim, maximum deliveries) returns `Delivery`
  values (id, fields, delivery count) and accepts `ack`, `nack` and
  `deadLetter` decisions per delivery.
- **One read per loop**, choosing by capability: `XREADGROUP ... CLAIM
  minIdle` (Redis 8.4+), else `XAUTOCLAIM` followed by `XREADGROUP` (6.2+).
  Deliveries over the maximum count go to a dead-letter stream with their
  history.
- **Acknowledge and delete** with `XACKDEL` where available (Redis 8.2,
  Valkey 9.2), else `XACK` plus `XDEL` in one pipeline.
- **Idempotent producers**: `StreamProducer::add()` uses `IDMP` when the
  server has it (Redis 8.6) and documents at-least-once delivery otherwise.
- **Cluster**: one stream lives in one slot; the consumer reads one stream per
  call, and multi-stream reads require one hash tag (ADR-011).
- **Deadlines**: the block time follows ADR-009, so a blocked read cannot
  outlive the operation deadline.
- The consumer is the primitive kariricode/queue can build a streams driver on
  (ADR-024); the queue's semantics (retries, batches, priorities) stay in the
  queue.

## Consequences

### Positive

- A dead worker's jobs return to the group after the idle time, without a
  hand-written reserved set.

### Negative

- Streams do not order by priority; a priority queue keeps sorted sets.

## Alternatives Considered

- **Lists with `BLMOVE` to a processing list:** reliable when done carefully,
  but recovery needs a sweeper; streams have it in the server.

## References

- `redis/redis` 8.12.2 `xreadgroup.json` (history 8.4.0, 8.10.0),
  `xadd.json` (`IDMP` since 8.6.0), `xackdel.json` (8.2.0), `xnack.json`;
  `valkey-io/valkey` 9.2.2 `xackdel.json` (9.2.0).
- symfony/redis-messenger `Transport/Connection.php`; Symfony 7.3 and 8.1
  release notes; kariricode/queue `RedisDriver`; ADR-009; ADR-011; ADR-024.
