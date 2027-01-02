# ADR-008: Connection Lifecycle — Discard on Any Doubt, RESET on Reuse, Guard the Owner Process

## Status

Accepted — design baseline for 1.0.0; amended 2026-12-18 (milestones M3 and M4)

## Date

2026-12-16

## Context

Connections reused in an unknown state are behind some of the longest
threads of the study:

- phpredis #1222 (81 comments): after a read timeout on `RedisCluster`, the
  connection returns wrong values; with persistent connections the problem
  survives `close()`.
- phpredis #1920 (open): persistent connections to different databases trade
  databases between requests, so keys land in the wrong database.
- predis #1629: after a communication error a persistent connection stays in
  the worker with unread bytes; the project's answer was a retry option that
  forces a reconnect.
- phpredis #2536: the liveness check sends `AUTH` twice.
- phpredis #474 (45 comments) and #2491 (open): a connection inherited across
  `fork()` is used by parent and child at once; the maintainer suggests
  tracking the owner PID and reconnecting.

A connection is only reusable when the client knows exactly what the server
holds for it: no unread reply, no open `MULTI`, no `WATCH`, no subscription,
the intended database, user and tracking mode.

### Prior Art

- `RESET` (Redis 6.2 and Valkey): "mimicking the effect of disconnecting
  and reconnecting"; it discards `MULTI` and `WATCH`, aborts Pub/Sub, turns
  tracking off, returns to `READWRITE`, cancels `ASKING`, sets `CLIENT REPLY
  ON`, returns to RESP2 and database 0, exits `MONITOR`, de-authenticates the
  connection, and turns off `NO-EVICT` and `NO-TOUCH`. Its reply is the
  simple string `RESET`.
- Valkey GLIDE drops clients inherited after `fork()`; redis-py's connection
  pool checks the PID and resets itself in the child.
- The Sentinel client guidelines require a new master lookup on every
  reconnection.

## Decision

- **States.** `Closed → Connecting → Handshaking → Ready ⇄ Busy(n pending) →
  Ready`, plus `Subscribed` for a connection that holds RESP2 Pub/Sub
  subscriptions, and `Poisoned`, from which the only transition is `Closed`.
  Transitions are a pure function of the current state and an event; illegal
  transitions are bugs and throw RD_4628.
- **Discard on any doubt.** A timeout, reset, EOF or protocol error while a
  reply is pending poisons the connection: its socket is closed and never read
  again, and every pending command of a pipeline on it fails with the same
  cause. A timed-out blocking command poisons it too, because the server may
  still deliver the reply later.
- **Reuse.** A connection kept beyond one operation (persistent sockets under
  PHP-FPM, pooled connections in workers) is checked out by sending `RESET`
  (servers from 6.2) and replaying the handshake (ADR-004): `HELLO 3` with
  credentials, `CLIENT SETNAME`, `CLIENT SETINFO lib-name kariricode-redis`
  and `lib-ver` (7.2 and later), `SELECT` when the database is not 0,
  `CLIENT TRACKING` when the client-side cache is on, `READONLY` on cluster
  replicas. The reset and the handshake go in one pipeline, one round trip.
  Servers before 6.2 are not reused across operations.
- **Keyed persistence.** A persistent socket's key is the hash of host, port,
  TLS settings, user, database, protocol and client name, so connections for
  different credentials or databases are never confused (phpredis #1920). The
  password itself is never part of a key or a log line.
- **Owner process.** Each connection records `getmypid()` when it opens. A
  connection whose PID differs from the current one is abandoned without
  writing to it (the parent still owns the socket) and replaced; the event
  `ConnectionAbandonedAfterFork` is dispatched (ADR-023).
- **Health.** An idle connection older than a configurable threshold sends
  `PING` in the same round trip as its first command's pipeline when the
  topology allows; a failed `PING` means a fresh connection, not a retry of
  the user's command on the old one.

Amended 2026-12-18 (milestone M3): before each exchange, an idle connection
is looked at without waiting, a zero-timeout `select` and `feof()`, which
peeks and reads a TLS closing alert as the end; a socket the server closed
(a restart, an idle timeout, Sentinel's `CLIENT KILL`) is replaced before
anything is sent, so a write is not lost to it. The look costs one
non-blocking `select` per exchange and leaves waiting bytes unread. It
cannot see a half-open connection; the `PING` above remains the answer to
that and arrives with the failover suite (M8, SPEC-001 §6.6).

Amended 2026-12-18 (milestone M4): an exchange is two steps a cluster
batch calls apart, `send()`, which writes the commands, and `collect()`,
which reads their replies, so a batch writes to every node before it reads
any reply (ADR-011). Between the two the connection is `Busy`; one left
there, because another node's write failed, is closed before its next
exchange, as any connection left in the middle of an exchange is.

## Consequences

### Positive

- The state a reused connection carries is defined, so the bugs above cannot
  occur by construction.
- Forked workers (pcntl, Swoole, process managers) are safe without user
  code.

### Negative

- One extra round trip when a connection is reused, paid once per checkout,
  not per command.
- Servers older than 6.2 get a new connection per operation.

## Alternatives Considered

- **Reuse and hope (`ping` before use):** `PING` proves the socket is alive,
  not that its `MULTI`, database or subscriptions are what the caller
  expects.
- **Read and discard pending bytes after an error:** the bytes may belong to a
  reply the server has not finished sending; only closing is safe.

## References

- phpredis #1222, #1920, #2536, #474, #2491; predis #1629 (SPEC-001 §1).
- `redis/redis` 8.12.2 `src/commands/reset.json` (since 6.2.0);
  `client-setinfo.json` (since 7.2.0); redis.io "Sentinel client spec"
  ("Handle reconnections"); KaririCode Spec 4.6.2 §12; ADR-004; ADR-016;
  ADR-023.
