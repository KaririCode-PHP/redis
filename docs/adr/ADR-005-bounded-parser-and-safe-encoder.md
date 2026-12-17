# ADR-005: A Strict, Bounded, Incremental Parser and an Encoder That Cannot Inject

## Status

Accepted — design baseline for 1.0.0; amended 2026-12-16 (milestone M1)

## Date

2026-12-16

## Context

Two failure classes in the studies come from the codec itself. Predis
3.0.0-RC1 to 3.2.x let a CRLF inside a pipelined argument on cluster and
replication connections split one command into two, a command injection
scored CVSS 9.8 (CVE-2026-84372, GHSA-w6f5-v2h6-g786, fixed in 3.3.0). And
"Error while reading line from the server" is the most repeated Predis error
(#32, #33, #507), raised whenever a read ends in the middle of a reply,
without saying whether the cause was a timeout, a closed socket or a
malformed frame. A parser that assumes one read returns one whole reply
fails under exactly the conditions production adds: large replies, slow
networks, TLS record boundaries.

A client must also defend itself from the server side: a compromised or
misbehaving endpoint (a proxy, a MITM without TLS) can announce a 2 GB bulk
string or nest aggregates without end.

### Prior Art

- RESP specification: requests are arrays of bulk strings; inline commands
  exist for telnet and are not for clients.
- hiredis's reader: incremental, with limits on buffered bytes and on the
  number of elements of an aggregate.
- Redis's own `proto-max-bulk-len` (512 MB by default) bounds what the server
  accepts.

## Decision

- **Encoder.** Every command is written as a RESP array of bulk strings, with
  each length computed from the bytes; no argument is ever written as an
  inline string, so a CR or LF inside a value is data, never a separator.
  Integers are written in decimal; floats in their shortest round-trip
  decimal form, `inf` and `-inf` for the infinities; NaN is refused before
  sending (RD_4760). The same encoder serves single commands, pipelines and
  transactions; there is no second code path for "aggregate" connections.
- **Parser.** A state machine over one buffer: `feed(string $bytes)` appends,
  `next()` returns the next complete reply or `null` when more bytes are
  needed. It never blocks and never reads a socket. Partial frames survive any
  split, at any byte.
- **Strictness.** Every frame is validated: the type byte, digits of lengths,
  the CRLF after each line and after each bulk payload, the double grammar of
  the RESP3 specification (plus the NaN spellings servers before 7.2 send),
  `#t`/`#f` booleans, the `fmt:` prefix of verbatim strings. Anything else is
  RD_4650 with the offset and the expected token.
- **Limits** (configurable, with these defaults): bulk length 512 MB (the
  server's own `proto-max-bulk-len` default), line length 64 KB for simple
  strings, errors, numbers and doubles, aggregate length 16,777,216 elements,
  nesting depth 64. A frame announcing more than a limit raises RD_4651 as
  soon as its header is read, before any of its payload is buffered.
- **After a protocol error the connection is poisoned** (ADR-008): the stream
  position is unknown, so no later reply can be trusted.
- **Verification.** Property-based tests round-trip generated values through
  the encoder and parser and split the bytes at every position; a
  differential test replays recorded server traffic from Redis and Valkey; a
  fuzz corpus (truncations, wrong lengths, bad type bytes, deep nesting)
  runs in the conformance suite.

Amended 2026-12-16 (milestone M1): the verification runs in the unit and
integration suites. Unit cases read every frame split at every byte, read
the encoder's output back through the parser, and give each rule of the
grammar and each limit its own malformed frame (truncations, wrong lengths,
bad type bytes, deep nesting). In place of recorded traffic, the
integration suite compares the parser with every type `DEBUG PROTOCOL`
makes Redis 8.12.2 and Valkey 9.2.2 send, in RESP2 and RESP3, so the
comparison cannot fall behind the servers it describes.

## Consequences

### Positive

- Command injection through arguments is impossible by construction, on
  every path.
- A short read is "need more bytes", never an error; a real error says which
  byte broke which rule.

### Negative

- Strictness rejects server bugs a lenient client would ignore; each such
  rejection is a reportable server or proxy defect, recorded when found.

## Alternatives Considered

- **Inline commands for short requests:** a few bytes saved, and the CRLF
  injection class back in scope.
- **Line-oriented reading with `fgets()`:** the model behind "Error while
  reading line"; it cannot express partial frames or limits.

## References

- GHSA-w6f5-v2h6-g786 (CVE-2026-84372); predis #32, #33, #507.
- RESP3 specification, "Simple types", "Double", "Verbatim string",
  "Streamed strings"; redis.io "Redis serialization protocol specification"
  ("Sending commands to a Redis server").
- KaririCode Spec 4.6.2 §19.3 (property-based testing); ADR-007; ADR-008.
