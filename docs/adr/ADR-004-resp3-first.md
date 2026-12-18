# ADR-004: RESP3 First Through HELLO, RESP2 as Fallback, One Reply Model

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

RESP3 carries what a correct client needs and RESP2 cannot express: maps,
doubles, booleans, big numbers, verbatim strings, and push data that the
server sends outside the request-reply order. Client-side caching on one
connection (ADR-017), Pub/Sub on a connection that still runs commands, and
the maintenance notifications of managed services (ADR-022) all depend on
pushes. Among the seven PHP clients studied, RESP3 is partial in Predis (a
push shifts later replies, predis #1791), absent in clue/reactphp-redis
(#98) and requested in phpredis (#2689).

### Prior Art

- RESP3 specification: a connection starts in RESP2; `HELLO 3` switches it
  and returns a map with `server`, `version` and `proto`, plus `id`, `mode`,
  `role` and `modules` on Redis; `-NOPROTO` or an unknown-command error means
  the server cannot switch; wrong credentials in `HELLO` leave the connection
  in RESP2.
- RESP3 specification: push data is interleaved with replies only at the top
  level, never inside an aggregate, and does not change the order of replies;
  an attribute precedes the reply it describes and is not part of it.
- redis-py, node-redis, Lettuce and rueidis default to RESP3 on servers that
  support it.

## Decision

- **Handshake.** Every connection sends `HELLO 3`, with `AUTH user password`
  and `SETNAME name` when configured, as its first command. A `HELLO` reply
  map gives the server name, version, mode, role and, on Valkey 8.1 and
  later, `availability_zone`; the connection keeps them as its `ServerInfo`.
- **Fallback.** On `-NOPROTO` or `ERR unknown command 'HELLO'`, the
  connection stays in RESP2 and authenticates with `AUTH`, then `CLIENT
  SETNAME`. A configuration may pin RESP2 (for proxies that mishandle RESP3)
  or require RESP3 (fail with RD_4653 when the server cannot switch). Wrong
  credentials in `HELLO` are an authentication failure, never a reason to fall
  back.
- **One reply model.** Both protocols decode into the same PHP values:

  | RESP | PHP |
  | --- | --- |
  | null, RESP2 `$-1` and `*-1` | `null` |
  | number | `int` |
  | double, including `inf`, `-inf`, `nan` and the pre-7.2 NaN spellings | `float` |
  | boolean | `bool` |
  | blob string, simple string | `string` |
  | big number | `Reply\BigNumber` (decimal string, no precision loss) |
  | verbatim string | `Reply\VerbatimString` (format and text) |
  | array, set | `list` |
  | map | `Reply\Map` (ordered pairs; keys keep their type, so the field `"123"` stays a string) |
  | simple or blob error, inside an aggregate | `Reply\ErrorReply` (prefix and message) |
  | simple or blob error, as the whole reply | thrown as the mapped exception (ADR-007) |

- **Pushes** never reach the caller as a reply. The parser hands each push to
  the connection's `PushRouter`, which dispatches by kind (`message`,
  `smessage`, `invalidate`, subscription confirmations) and drops unknown
  kinds after reporting them (ADR-023).
- **Attributes** are parsed and delivered to an optional
  `AttributeListener` with the command they belong to; they never change the
  value returned.

## Consequences

### Positive

- Typed values without guessing (a `1` is an `int`, a `1.0` double is a
  `float`), and pushes cannot desynchronise replies.
- Features that need RESP3 (ADR-017, ADR-018, ADR-022) have a common base.

### Negative

- `Reply\Map` instead of a PHP array for maps: typed command decoders
  (ADR-026) convert it to the shape each command documents, and callers of
  the generic `execute()` handle the object.

## Alternatives Considered

- **RESP2 only (phpredis's default):** no pushes, so no single-connection
  client-side caching and no maintenance notifications.
- **Maps as PHP arrays:** PHP turns a key such as `"7"` into the integer 7,
  so the hash field `"7"` could not be told from a map key the server sent
  as the integer 7, and `array_merge()` would renumber it. (`"007"` stays a
  string: PHP converts only canonical decimal integers.)

## References

- RESP3 specification, sections "Double", "Push type", "Attribute type",
  "The HELLO command and connection handshake"; Valkey 9.2.2
  `src/commands/hello.json` history (8.1.0 `availability_zone`).
- predis #1791; clue/reactphp-redis #98; phpredis #2689; ADR-005; ADR-007;
  ADR-017; ADR-018; ADR-022.
