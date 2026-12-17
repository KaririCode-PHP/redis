# ADR-027: One Class per Failure, in the Family of Whoever Must Act

## Status

Accepted — corrects ADR-007 (one class per kind of cause; its family table)
and the families named in ADR-012

## Date

2026-12-17

## Context

ADR-007 set one exception class per kind of cause and chose the
kariricode/contract family of each cause by the name of the Redis error:
`NOAUTH` Unauthenticated, `NOPERM` PermissionDenied, `OOM`
ResourceExhausted, `WRONGTYPE` Conflict, `NOGROUP` NotFound, a malformed
frame Protocol, a refused argument Validation. Two rules of the ecosystem
say otherwise.

- **The class.** kariricode/exception, whose bases these classes extend,
  sets one final class per failure, built by named constructors whose text
  states the rule that was broken and never repeats the rejected value (its
  SPEC-001 §4 and README; errata E-047), with the data of the failure in
  typed properties (its ADR-001 §6). A class per kind with a free-text
  `$reason` or `$rule` let each caller write the message, and the parser
  repeated rejected bytes in it.
- **The family.** A family is not a label of the error: it is the answer
  every edge of the application gives (Specification ADR-001 and ADR-002).
  kariricode/exception's `Category::of()` reads it (its ADR-005), and seven
  families are faults of the application's caller (`isClientFault()`): an
  edge answers them with a 4xx and, for Validation, Protocol and NotFound,
  shows the exception's message. To the application, Redis is a
  dependency.

Measured on 2026-12-17 with kariricode/exception 2.1.11 (`Category::of()`,
`Failure::of()`) on the classes of M1: a malformed frame answered HTTP 400
and showed "report the server or proxy if it repeats" to the application's
client; a reply over a limit showed `ParserLimits::$bulkBytes`; a NaN
argument answered 422 and showed the command's name. kariricode/circuit-breaker,
whose `ignoreClientFaults` is on by default, did not count a malformed
frame, so a server that sends only garbage never opens the breaker. Read
the same way, the table of ADR-007 answers 401 when the application's Redis
password is wrong, 429 when Redis is out of memory, and 404 with the message
when a consumer group is missing.

The contract's own texts agree with the edge: Runtime is a store, a peer or
a dependency that did not answer as expected; capacity the server lacks, a
full pool among it, is Runtime and not ResourceExhausted; Conflict is a
race lost to another writer; Unauthenticated and PermissionDenied come from
the authentication and the authorization of the application's caller
(Specification ADR-001, the column of sources). Specification §8.4 sends
bugs and infrastructure faults to the edge's generic text and correlation
ID.

An accepted record is not edited (Specification §17.3), so this record
corrects ADR-007 and ADR-012, and their text stays as accepted.

## Decision

1. **One final class per failure.** A private constructor fixes the code;
   each named constructor is one rule, with a fixed text that never repeats
   the rejected value; the data of the failure is a typed property
   (`offset`, `maximum`). An exception is built where it is thrown, so
   kariricode/exception reports that line (its SPEC-001 §2.1). The names of
   ADR-007's table (`TimedOutException`) become one class per code as each
   milestone raises it.
2. **No fault of the application's caller.** Every exception of the package
   takes one of three families:

   | Family | When | Edge answer (Specification ADR-001) |
   | --- | --- | --- |
   | Runtime | the server, or the path to it, failed and a later call may succeed: connections; the server states `LOADING`, `BUSY`, `READONLY`, `MASTERDOWN`, `CLUSTERDOWN`, `TRYAGAIN`, `MISCONF`, `NOREPLICAS`; `OOM`, the server's client limit and a full pool; a reply the client cannot take (malformed, over a limit, of another shape); the topology; an error reply SPEC-001 §9.2 does not map | HTTP 503 or 500, gRPC `UNAVAILABLE`, generic text |
   | DeadlineExceeded | a time budget ran out | HTTP 504, gRPC `DEADLINE_EXCEEDED`, generic text |
   | Configuration | only a change of configuration or of code fixes it: the DSN and the options; credentials and access (`NOAUTH`, `WRONGPASS`, `NOPERM`, `DENIED`, a refused re-authentication); a feature the server lacks (`NOPROTO`, RESP3); a call the calling code got wrong (a name or an argument refused before sending, `ERR` syntax, arity or unknown command, `WRONGTYPE`, `CROSSSLOT`, keys in several slots, `EXECABORT`, `NOSCRIPT` outside the script helper, `NOGROUP`, `BUSYGROUP`, `BUSYKEY`, a command the context forbids, a redirect on a client not set up for cluster, a master name no Sentinel knows); a state transition SPEC-001 §6.1 forbids | HTTP 500, gRPC `INTERNAL`, generic text; a queue moves the job to its dead letters at once (Specification ADR-002) |

   The calling code's mistakes take Configuration as the misuse exceptions
   of the ecosystem do: six `*MisuseException` classes in
   kariricode/async, kariricode/eventloop and kariricode/queue. The
   Specification erratum proposed with this change writes that rule down.
3. SPEC-001 §9.1 gives every code its family by this table. Where ADR-012
   never retries "every `Validation` and `Conflict` error", it reads every
   error the calling code causes, which is now Configuration.
4. `ArfaConformanceTest::noExceptionIsAFaultOfTheCaller` builds every
   named constructor and fails when `Category::of()` reads a fault of the
   caller.

## Consequences

### Positive

- An edge answers a Redis failure with its generic text and a correlation
  ID; the message, which names commands, limits and classes, stays in the
  logs (CWE-209).
- A circuit breaker counts a server that misbehaves; a queue retries what a
  later call may finish and dead-letters what only a change fixes.

### Negative

- An application that answers a Redis condition as its own caller's fault
  (a missing consumer group as a 404) catches the class and throws its own
  exception: the client cannot know what the application's caller did.
- A circuit breaker also counts the calling code's mistakes as failures of
  Redis. `CircuitBreakerConfig::$ignoredExceptions` lists the classes to
  leave out, until the Specification gives misuse a family of its own.

## Alternatives Considered

- **Keep the families by the name of the error (ADR-007):** the
  measurements in the context.
- **Validation for the calling code's mistakes:** an edge answers 422 and
  shows the message to a caller who did not write the call.
- **Runtime for them:** a retry policy repeats a call that fails the same
  way every time.
- **A family of its own for misuse:** a change to kariricode/contract and
  to every protocol package, which the Specification decides; this package
  follows when it lands.

## References

- KaririCode Specification ADR-001 (decision 3 and the matrix) and
  ADR-002; Spec 4.6.2 §8.4 and §17.3; errata E-047.
- kariricode/exception SPEC-001 §2.1, §2.5 and §4, ADR-001 §6, ADR-005;
  kariricode/contract `Exception\Runtime`, `Exception\ResourceExhausted`,
  `Exception\Conflict`, `Exception\Unauthenticated` and
  `Exception\PermissionDenied`.
- kariricode/circuit-breaker `CircuitBreakerConfig::isIgnored()`; the
  `*MisuseException` classes of kariricode/async, kariricode/eventloop and
  kariricode/queue.
- ADR-007; ADR-012; SPEC-001 §6.1 and §9.
