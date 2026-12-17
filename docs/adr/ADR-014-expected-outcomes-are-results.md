# ADR-014: Expected Outcomes Are Result Objects, Not Exceptions

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Several Redis operations end in a normal "no" that the caller must handle on
every call: a `WATCH`ed key changed and `EXEC` returns nil; a lock is held by
someone else; a compare-and-set finds another value; `WAIT` reaches fewer
replicas than asked; a key is missing. kariricode/nosql throws
`TransactionException` 6263 for the aborted `EXEC` (nosql ADR-016), and
phpredis returns `false` for both "missing" and "error", which Laravel had to
untangle (phpredis returns `false` for a missing key where Predis returns
`null`).

The KaririCode Specification draws the line: an outcome that is a normal
branch the caller must handle (validation, authorization, an optimistic-lock
conflict) is a domain Result object; a breach of a checkable precondition or
an infrastructure fault throws (Spec §8.1, §8.2).

### Prior Art

- KaririCode Spec §8.2: purpose-named result types
  (`AuthorizationResult`, `ValidationResult`) over generic containers.
- redis.io "Transactions": a nil `EXEC` reply means the transaction was not
  executed because a watched key changed.

## Decision

- **Missing values are `null`**, never `false`, on every typed method; a
  `false` only means the boolean the command defines (`SET ... NX` not set,
  `EXPIRE` on a missing key).
- **Purpose-named results**, each a `final readonly class` with query
  methods:

  | Operation | Result | Normal outcomes |
  | --- | --- | --- |
  | `transaction()` | `TransactionResult` | `committed()` with one reply per command (errors as `Reply\ErrorReply` values), `aborted()` when a watched key changed |
  | `Lock::acquire()` | `LockAcquisition` | acquired (with its token and expiry), held by another owner, timed out waiting |
  | compare-and-set, compare-and-delete | `ConditionalWrite` | written, condition not met |
  | `waitForReplicas()` | `ReplicationAck` | the number of replicas and AOF copies that acknowledged |
  | `SET` with `NX`/`XX` | `bool` | set or not |
  | session lock (ADR-020) | `SessionLock` | acquired, waited and acquired, gave up |

- **Exceptions remain** for infrastructure faults and contract breaches
  (ADR-007), including `EXECABORT` (a queued command was refused, a caller
  bug) and a transaction whose keys span slots (RD_4603).
- A pipeline returns `PipelineResult`, which answers per position whether the
  reply is a value or an error, and `throwFirstError()` for callers that want
  the exception.

## Consequences

### Positive

- An optimistic-lock retry loop is a `while ($result->isAborted())`, not a
  `try`/`catch` on an exception class, and the compiler sees every branch.

### Negative

- Callers migrating from nosql 4.x replace `catch (TransactionException)` for
  code 6263 with a result check; the adapter for nosql keeps its contract
  (ADR-024).

## Alternatives Considered

- **Exceptions for every non-success:** the antipattern Spec §18 names for
  expected outcomes.
- **Generic `Result<T, E>`:** allowed by Spec §8.6, less clear here than
  names that say what happened.

## References

- KaririCode Spec 4.6.2 §8.1, §8.2, §8.6, §18; kariricode/nosql ADR-016;
  `tillkruss/laravel-phpredis` (false versus null).
- redis.io "Transactions"; ADR-007; ADR-019; ADR-020; ADR-024.
