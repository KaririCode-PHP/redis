# ADR-003: Sans-I/O Layers; Only Transports Touch Sockets

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

The studied clients mix protocol, routing and I/O in the same classes.
The consequences show up in the issues: amphp/redis and clue/reactphp-redis
re-implement RESP for their event loops and lag behind (RESP3 is open in
clue #98, `LOADING` handling in amphp #67); Predis's cluster connection reads
replies inside its routing code, so a RESP3 push shifts every later reply
(predis #1791). A failure that depends on timing cannot be reproduced in a
unit test when parsing and routing need a live socket.

The KaririCode ecosystem needs the same client at ARFA level 1 (PHP-FPM, CLI)
and level 2 (kariricode/eventloop with Fibers); duplicating the protocol per
runtime is the mistake the async PHP clients made.

### Prior Art

- The "sans-I/O" style of Python's h11 and h2: protocol state machines that
  consume bytes and produce events, with I/O supplied by the caller.
- hiredis separates its reader (bytes in, replies out) from its contexts.
- redis-py shares one parser between its sync and asyncio clients.

## Decision

The package is built as five layers; each depends only on the ones below it,
and only the transport performs I/O.

| Layer | Holds | I/O |
| --- | --- | --- |
| Protocol | RESP encoder, incremental parser, reply model | none |
| Catalog | command metadata, key extraction, hash slots, policies | none |
| Connection | handshake plan, state machine, reuse rules | through a `Transport` port |
| Topology and routing | standalone, Sentinel, cluster maps; redirect and retry decisions | through connections |
| Client | typed commands, pipelines, transactions, scripts, higher-level modules | through the router |

- `Transport` is the only port that reads and writes bytes: `open`, `write`,
  `read` with a deadline, `close`, and `poll` across several transports for
  cluster pipelines. `StreamTransport` implements it over
  `stream_socket_client()` for TCP, TLS and Unix sockets.
- Decisions are pure functions over values: "which node for this command",
  "is this reply a redirect", "may this failure be retried" take the
  topology, the command and the failure, and return a decision object. They
  are unit-tested without sockets.
- Tests of the connection and routing layers run against `RecordedTransport`,
  a transport that replays recorded server traffic (bytes and timing events
  such as "timeout after N bytes"), so timing bugs become deterministic
  tests (§19.2: a double only at the I/O boundary).
- A future `kariricode/redis-async` package (ADR-018) supplies a
  non-blocking transport over kariricode/eventloop and reuses the four
  upper layers unchanged.

## Consequences

### Positive

- Every failure scenario of SPEC-001 §15 has a unit test with recorded
  traffic, and an integration test against a real server where the server can
  produce it.
- One protocol implementation for both runtimes.

### Negative

- More types than a monolithic client; the boundary objects (decisions,
  frames) are small value objects and have to be kept small (§13).

## Alternatives Considered

- **A connection class that parses and routes:** simpler at first, and the
  structure behind predis #1791 and the async clients' drift.
- **Generators/coroutines inside the protocol layer:** ties the core to one
  concurrency model; the event loop belongs to the async transport.

## References

- clue/reactphp-redis #98; amphp/redis #67; predis #1791 (SPEC-001 §1).
- KaririCode Spec 4.6.2 §4 (conformance levels), §12 (connection-pool
  confinement), §19.2 (doubles policy); ADR-018.
