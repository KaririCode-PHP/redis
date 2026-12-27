# ADR-012: Retry Only What the Server Did Not Run, or What Only Reads

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

A client that retries too little turns every failover into an outage; one
that retries too much runs `INCR` twice. Predis added a retry that forces a
reconnect after its persistent-connection bug (#1629), and wrappers in
applications often retry on any exception. The information needed
to decide is usually lost by the time an exception reaches the caller:
whether the bytes left the client, whether the server rejected the command,
or whether the reply was merely lost.

### Prior Art

- redis.io "Error handling": retry connection errors with backoff, fail fast
  on command errors, degrade on resource errors.
- redis.io "Redis cluster specification": `MOVED` and `ASK` mean the node did
  not serve the command; `TRYAGAIN` may be retried "after some time".
- redis-py retries on a configurable set of exceptions with exponential
  backoff and jitter; Lettuce re-queues commands that never left the client
  after a reconnect.
- kariricode/contract `Resilience\RetryPolicy` (`shouldRetry()`,
  `delayMilliseconds()`), implemented by the ecosystem's resilience
  components.

## Decision

- Every failure carries `Execution` (ADR-007): `NotSent`, `Rejected`,
  `Unknown` or `Executed`.
- **Safe without conditions** (the server did not run the command):
  `NotSent` (connect failure, a write that failed before the last byte of the
  command), and `Rejected` with a redirect or transient refusal: `MOVED`,
  `ASK` (both followed, not counted as retries), `TRYAGAIN`, `CLUSTERDOWN`,
  `LOADING`, `MASTERDOWN`, `READONLY` after rediscovery (ADR-010).
- **Safe only for read-only commands**: `Unknown` (timeout or reset after the
  command was sent). A command is read-only when the catalog flags it
  `READONLY` and every key specification is `RO` (ADR-006); a caller may mark
  a write as idempotent for one call (`Idempotent::Yes`), taking that
  responsibility.
- **Never retried automatically**: `BUSY` (a script is running and may run
  for long), `OOM`, `NOAUTH`, `WRONGPASS` (one re-authentication is attempted
  first, ADR-016), `NOPERM`, every `Validation` and `Conflict` error, and
  anything `Executed`.
- **Budget.** At most 3 attempts by default, exponential backoff with full
  jitter from 50 ms, capped at 1 s, and always inside the operation deadline
  (ADR-009): a retry that cannot finish before the deadline is not started.
- **Delegation.** The decision above is `DefaultRetryPolicy`, which
  implements `KaririCode\Contract\Resilience\RetryPolicy`; an application may
  pass its own policy, and kariricode/circuit-breaker may wrap the client
  (ADR-022) without the client knowing.
- Each retry dispatches `RetryScheduled` with the cause and delay (ADR-023).

Amended 2026-12-18: `Idempotent` is an enum, so a call is marked
`Idempotent::Yes` (it was written `Idempotent::yes()`). The diagnostics
record whether the call may run twice, so a policy decides from the
exception alone (SPEC-001 §8.5, §9.3).

## Consequences

### Positive

- Failovers and resharding are absorbed for every command, and a lost reply
  never doubles a write the caller did not declare idempotent.

### Negative

- After a timeout on a write the caller sees the exception even when the
  write may have succeeded; the exception says `Unknown`, which is the truth.

## Alternatives Considered

- **Retry everything a few times:** duplicates non-idempotent writes.
- **Never retry, leave it to the application:** every application then needs
  to know which Redis errors mean "not executed".

## References

- predis #1629 (SPEC-001 §1); redis.io "Error handling", "Redis cluster
  specification" (`TRYAGAIN`); kariricode/contract
  `KaririCode\Contract\Resilience\RetryPolicy`; ADR-007; ADR-009; ADR-010;
  ADR-016; ADR-022; ADR-023.

## Aggregate execution boundary (maintainer-approved amendment)

A node-local rejection or not-sent failure cannot describe the aggregate
when a sibling request was dispatched. Such a failure, and a failed merge
with a successful sibling, is RD_4707 with aggregate execution Unknown and
the original failure retained as cause. Pending connections are discarded.
The whole operation is never replayed unless independently idempotent,
regardless of the configured retry policy (SPEC-001 §8.2, §8.5, §9.1).
