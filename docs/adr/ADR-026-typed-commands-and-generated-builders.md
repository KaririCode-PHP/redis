# ADR-026: Typed Commands Where the Shape Matters, Generated Builders for the Rest

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

The PHP clients either hand-write a method per command (phpredis, Predis,
Relay), which leaves new commands unsupported until someone writes them, or
expose a raw call with untyped replies. The opportunities study counted the
commands Redis 8.x and Valkey 9.x added without typed support in any PHP
client (vector sets, hash field expiration, the Array type, `MSETEX`,
`DELEX`, the stream options of ADR-021), and the community study found
almost no requests for them, while return-shape changes in existing commands
broke applications (phpredis #2562). The official sources describe both the
arguments of every command and, since Redis 7.2, its reply schema.

### Prior Art

- `redis/redis` `src/commands/*.json`: `arguments` (type, token, optional,
  multiple, `oneof`, `block`, per-argument `since`) and `reply_schema` (JSON
  Schema of the RESP2 and RESP3 replies).
- rueidis: command builders generated from these files, with the next legal
  argument as the only method available at each step.
- Valkey GLIDE: typed methods per command over a generic core.

## Decision

- **Generic first.** `Client::execute(Command $command): mixed` runs any
  command, with keys found by the catalog (ADR-006), prefix and routing
  applied, and the reply in the model of ADR-004. Nothing the server supports
  is out of reach on day one.
- **Typed methods for the families the ecosystem uses** (strings, keys,
  hashes, lists, sets, sorted sets, streams, scripts and functions, Pub/Sub,
  server basics), grouped in interfaces (`StringCommands`, `HashCommands`,
  ...) that `Client` implements. Each method validates its arguments before
  sending (RD_4760), decodes the reply into one documented shape (ADR-015)
  and is checked against the reply schema of every server in the matrix
  (ADR-025). Options with several forms are value objects (`Expiry`,
  `SetCondition`, `ScoreRange`, `StreamTrim`), never boolean flags.
- **Generated builders** (`KaririCode\Redis\Command\Generated`), one class
  per official command, produced by the catalog generator from the argument
  schema: they build a correct `Command` (tokens, order, `oneof` choices,
  per-server availability in the docblock) and return the raw reply. They
  cover every command the typed layer does not, including vector sets
  (`VADD`, `VSIM`), the Array type, JSON, TimeSeries, Search and the
  probabilistic structures that Redis 8 ships in its core. A typed method may
  later replace a builder's raw reply without changing the builder.
- **Module and unknown commands** go through `execute()` with keys found by
  `COMMAND INFO`, or marked with `Key` when the server cannot say.
- Typed families beyond the first release are added by demand, recorded in
  the CHANGELOG with the server versions that support them.

## Consequences

### Positive

- New server commands are usable the day the catalog is regenerated, with
  correct argument order, without waiting for hand-written methods.
- Typed methods stay few enough to keep their shapes promised (ADR-025).

### Negative

- Two layers to document; the README's table says, per family, whether it is
  typed or generated.

## Alternatives Considered

- **Hand-write every command (phpredis, Predis):** the backlog the
  opportunities study found.
- **Generate typed decoders from `reply_schema` for every command:** the
  schemas use `oneOf` and nested maps that do not map to one PHP shape
  without a decision per command; generated decoders would be typed in name
  only.

## References

- phpredis #2562 (SPEC-001 §1); opportunities study (SPEC-001 §1, O11).
- `redis/redis` 8.12.2 `src/commands/*.json` (`arguments`, `reply_schema`);
  rueidis `hack/cmds`; ADR-004; ADR-006; ADR-015; ADR-025.
