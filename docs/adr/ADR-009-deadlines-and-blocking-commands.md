# ADR-009: Deadlines, Not Just Timeouts; Blocking Commands Set Their Own Read Budget

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Timeouts in the PHP clients are a socket option: one read timeout for every
command. A `BLPOP key 30` or `XREADGROUP ... BLOCK 30000` under a 5-second
read timeout fails after 5 seconds and leaves the reply in flight; the
classic Predis reports are this case ("Error while reading line", where the
read timeout breaks blocking commands and subscriptions). The opposite
mistake, a long read timeout for everything so blocking commands survive,
lets a dead node hang a request for that long. Retries and redirects make it
worse: a command that follows two `MOVED` and one retry can take four times
the configured timeout, and nothing bounds the total.

Managed services add planned slowness: during maintenance Redis Cloud and
Redis Software announce "relaxed timeouts" to clients that support smart
client handoffs (redis.io "Smart client handoffs").

### Prior Art

- go-redis: `ReadTimeout` for normal commands, and blocking commands add the
  command's own timeout to it.
- redis-py: `socket_timeout` plus `retry` objects with a total budget.
- gRPC: one deadline per call, propagated through every hop and retry.

## Decision

- **Three budgets.** `connectTimeout` (TCP and TLS handshake), `readTimeout`
  (per reply) and `operationDeadline` (the whole operation: connection,
  handshake, redirects, retries, every pipeline batch). Defaults: 1 s, 2 s and
  5 s; each is configurable per client and per call.
- **Monotonic time.** Deadlines are absolute instants on `hrtime()`; every
  wait computes the time left from the deadline, never from a fresh timeout,
  so retries cannot extend an operation (Spec §4: durations use the
  monotonic clock).
- **Blocking commands.** For a command with the `BLOCKING` flag in the
  catalog (ADR-006), the read budget of that reply is the command's own block
  time plus `readTimeout`: the timeout argument of `BLPOP`, `BRPOP`,
  `BRPOPLPUSH`, `BLMOVE`, `BLMPOP`, `BZPOPMIN`, `BZPOPMAX`, `BZMPOP`, `WAIT`,
  `WAITAOF`, Redis 8.10's `BLMOVEM` and 8.12's `BZMOVE`, and the `BLOCK`
  milliseconds of `XREAD` and `XREADGROUP` (the 14 commands flagged
  `BLOCKING` in Redis 8.12.2; Valkey 9.2.2 flags 12 of them). A block time of 0
  (wait forever) is allowed only when the caller passes an operation deadline
  of `Deadline::none()` explicitly; otherwise it is refused before sending
  (RD_4660). The extractor per command is generated from the argument schema
  and covered by tests.
- **No blocking commands inside pipelines or transactions by default**: they
  would hold the other replies; the pipeline builder refuses them (RD_4662)
  unless the caller opts in for that batch.
- **On expiry**, the exception says which budget expired, the phase, the time
  elapsed, the limit and the bytes received (ADR-007); the connection is
  poisoned if a reply was pending (ADR-008).
- **Relaxed timeouts** announced by a server (ADR-022) multiply `readTimeout`
  for the announced window; they never extend `operationDeadline`.

## Consequences

### Positive

- `BLPOP 30` works under a 2-second read timeout, and a dead node still fails
  in 2 seconds for everything else.
- The caller's deadline is a promise the client keeps, retries included.

### Negative

- Per-command extraction of block times must follow the argument schema of
  each server version; it is generated, tested, and covered by the catalog
  regeneration review.

## Alternatives Considered

- **One socket timeout (phpredis, Predis):** the source of the failures above.
- **Unbounded retries with per-attempt timeouts:** total latency grows with
  every attempt.

## References

- predis #32, #33, #507 (SPEC-001 §1); redis.io "Smart client handoffs"
  (relaxed timeouts); `redis/redis` 8.12.2 command flags `BLOCKING`.
- KaririCode Spec 4.6.2 §4 (monotonic clock for durations); ADR-006;
  ADR-007; ADR-008; ADR-022.
