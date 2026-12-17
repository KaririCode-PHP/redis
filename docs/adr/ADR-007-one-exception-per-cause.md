# ADR-007: One Exception per Cause, Coded, With Diagnostics and Retry Advice

## Status

Accepted — design baseline for 1.0.0; amended 2026-12-16 (the block) and 2026-12-17 (one class per failure)

## Date

2026-12-16

## Context

The most commented issue of phpredis is "read error on connection" (#70,
138 comments), and it is still open in another form (#1543, 41 comments);
Predis's most repeated error is "Error while reading line from the server"
(#32, #33, #507). In both, one message covers a read timeout, a socket the
server closed, a reset and a malformed frame, so the application cannot
decide whether to retry, and the operator cannot tell a slow command from a
dead node. The WordPress Redis Object Cache author had to explain on the
support forum that "read error on connection" usually means a timeout. The
official error reference adds a case the clients hide: a server in protected
mode answers `DENIED` and closes the connection, which redis-py reports only
as "Connection closed by server".

The KaririCode error model (Spec §8) identifies a failure by its
`kariricode/contract` family plus a code from the component's registered
block (`kariricode/exception` CODE-BLOCKS.md).

### Prior Art

- redis.io "Error handling": four categories (connection, command, data,
  resource) and the advice to retry the first, fix the second and degrade on
  the last.
- redis.io "Redis error messages": the prefixes a server sends (`WRONGTYPE`,
  `NOAUTH`, `WRONGPASS`, `NOPERM`, `OOM`, `LOADING`, `BUSY`, `READONLY`,
  `MASTERDOWN`, `NOREPLICAS`, `MISCONF`, `MOVED`, `ASK`, `CROSSSLOT`,
  `TRYAGAIN`, `CLUSTERDOWN`, `EXECABORT`, `NOSCRIPT`, `NOGROUP`, `BUSYGROUP`,
  `BUSYKEY`, `DENIED`) and the common `ERR` messages.
- redis-py and Jedis split connection, timeout, authentication and response
  errors into separate classes; Lettuce attaches the node to its exceptions.

## Decision

- The package claims the block **RD 4600–4799** in `kariricode/exception`
  CODE-BLOCKS.md before its first coded release; messages open with
  `[RD_NNNN]`. SPEC-001 §9 lists every code.
- **One code per cause, one exception class per kind of cause**, on the
  family bases of kariricode/exception, with a named constructor per code
  (the pattern of kariricode/nosql), so a caller can catch a kind
  (`TimedOutException`) or test a code (`RedisCode::ReadTimedOut`):

  | Cause | Family |
  | --- | --- |
  | connection refused, host not resolved, reset, closed by the peer, TLS handshake, `DENIED`, `LOADING`, `BUSY`, `READONLY`, `MASTERDOWN`, `CLUSTERDOWN`, `TRYAGAIN`, `MISCONF`, `NOREPLICAS`, a topology that cannot be resolved | Runtime |
  | connect, write or read timeout; the operation's deadline | DeadlineExceeded |
  | malformed frame, reply over a limit, a reply of the wrong shape, `NOPROTO` | Protocol |
  | `ERR` syntax, arity, unknown command, not an integer; `CROSSSLOT`; `EXECABORT`; an invalid argument caught before sending | Validation |
  | `WRONGTYPE`, `BUSYGROUP`, `BUSYKEY` | Conflict |
  | `NOAUTH`, `WRONGPASS` | Unauthenticated |
  | `NOPERM` | PermissionDenied |
  | `OOM`, `ERR max number of clients reached`, a full pool | ResourceExhausted |
  | `NOSCRIPT` (outside the script helper), `NOGROUP`, a Sentinel master name no Sentinel knows | NotFound |
  | an invalid DSN or option, a feature the server lacks | Configuration |
  | any other error reply | Runtime (fail closed: an unknown server condition is not the caller's fault) |

- **Diagnostics.** Every exception carries a `Diagnostics` value: the node
  (address, role, server version), the command name and subcommand (never
  the arguments), the phase (connect, handshake, write, read), the elapsed
  time, the limit that was hit, bytes written and read, the attempt number,
  redirects followed, and for server errors the prefix and message. A server
  message that echoes arguments (`ERR unknown command 'x', with args beginning
  with: ...`) is cut before the echo, and credentials and DSNs never appear
  (ADR-016).
- **Retry advice.** `Diagnostics::$execution` says whether the server
  executed the command: `NotSent`, `Rejected` (an error reply means it did not
  run), `Unknown` (sent, no reply) or `Executed`. ADR-012 decides retries from
  it; a `KaririCode\Contract\Resilience\RetryPolicy` sees it through the
  exception.
- **Errors as values.** Inside `EXEC` results and pipelines an error reply is
  a `Reply\ErrorReply` at its position (ADR-004); the caller asks the result
  for it, nothing is thrown for one failed element.

Amended 2026-12-16: the block was 4500–4699 until kariricode/rest-api
claimed 4500–4599 in the registry (kariricode/exception 2.1.10) before this
package did. Under rule 3 of CODE-BLOCKS.md the package takes the lowest free
block that fits, 4600–4799, and every code moves by +100, so the layout of
SPEC-001 §9.1 is unchanged. No code had been released.

Amended 2026-12-17: one final class per failure, not per kind of cause.
kariricode/exception, whose bases these classes extend, sets the rule in
its SPEC-001 §4 and README: one final class per failure, built by named
constructors whose text states the rule that was broken and never repeats
the rejected value (errata E-047), with the data of the failure in typed
properties (its ADR-001 §6). A class per kind with a free-text `$reason`
or `$rule` parameter let each caller write the message, so the class no
longer stated its causes, and the parser repeated rejected bytes in it.
Now each class fixes its code in a private constructor; each named
constructor is one rule, with a fixed text; the data (`offset`,
`maximum`) is a typed property. Callers catch a kind through the families
of kariricode/contract or through `RedisException`, and test a cause
through `RedisCode`. The names in the table above (`TimedOutException`)
become one class per code as each milestone raises it: M1 raises
`MalformedFrameException`, `ReplyLimitExceededException`,
`ArgumentRefusedException`, `InvalidCommandNameException` and
`InvalidOptionException`.

## Consequences

### Positive

- "Was it a timeout, which node, after how long, with what limit" is in the
  exception, and the edge maps it through `Category::of()` without knowing
  this package.
- Retrying becomes a decision on data, not on a message string.

### Negative

- About 70 codes in some 15 exception classes; a conformance test checks
  that every code has a named constructor, a family and a test.

## Alternatives Considered

- **One `RedisException` with a code (phpredis):** the status quo the
  studies document.
- **Exceptions for every non-success, including a `WATCH` abort:** Spec §8.1
  makes expected outcomes Result objects (ADR-014).

## References

- phpredis #70, #1543; predis #32, #33, #507; WordPress support forum
  (Redis Object Cache, "read error on connection").
- redis.io "Error handling", "Redis error messages" (`DENIED`); KaririCode
  Spec 4.6.2 §8.1, §8.4; kariricode/exception CODE-BLOCKS.md (rule 3);
  ADR-012; ADR-014; ADR-016.
