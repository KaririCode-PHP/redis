# ADR-001: Sources of Truth and Their Precedence

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Every PHP client studied encodes the Redis protocol and the behaviour of
commands from its own reading of the server, and the readings disagree.
phpredis turns error replies into `false`; Predis refuses commands it does
not know in a cluster (`JSON.SET`, predis #1095; `DEL` and `INFO` through
Drupal, drupal.org 2900947); both apply their key prefix to some commands
and not to others (nosql ADR-012, GLIDE #342). The same bug class reappears
because each client copies another client instead of the server.

The Redis project publishes what a client needs: the protocol
specification, the command metadata the server itself is built from, and
reference pages written for client authors. A client that reads those
first, and treats other clients as advice, inherits the server's answers
instead of a neighbour's mistakes.

### Prior Art

- `redis/redis-specifications`: RESP2, RESP3 and the provisional `redis`
  and `rediss` URI registrations.
- `redis/redis` `src/commands/*.json`: arity, flags, ACL categories, key
  specifications, command tips, argument schema, reply schema and history,
  the input from which the server generates `COMMAND INFO` and `COMMAND
  DOCS`.
- redis.io reference pages for client authors: protocol specification,
  key specifications, command tips, cluster specification, Sentinel client
  guidelines, client-side caching, connection URLs, error handling and the
  error message reference.
- redis-py resolves cluster routing from the server's `COMMAND` output
  (`DynamicPolicyResolver`); rueidis generates its command builders from the
  `src/commands` JSON. Both treat the server, not another client, as the
  reference.

## Decision

The sources rank as follows; a lower rank never overrides a higher one on
the question the higher one answers.

1. **The protocol specification** (`redis-specifications`, pinned by
   commit): wire format, types, handshake, push and attribute semantics.
2. **The official reference documentation** (redis.io, pinned by the
   commit of `redis/docs` read): client obligations in cluster, Sentinel,
   client-side caching, URLs and error categories.
3. **The official server source at a pinned tag**: `redis/redis` 8.12.2 and
   `valkey-io/valkey` 9.2.2 for command metadata and for behaviour the
   documentation does not state. Where the source and the documentation
   disagree on data the source generates (key specifications, flags, tips,
   history), the source wins and the disagreement is recorded. Example: the
   key-specs page says only `SORT` and `MIGRATE` have incomplete key
   specifications; the 8.12.2 source also marks `XREAD` incomplete, and the
   catalog follows the source.
4. **The server at run time**, for what it reports about itself: `HELLO`
   (version, mode, role, availability zone), `COMMAND INFO` for commands the
   pinned catalog lacks (modules, newer servers), `CLUSTER SHARDS` and
   `SENTINEL` replies for topology. Run-time answers fill gaps; they never
   relax a protocol rule.
5. **Other clients** (redis-py, Jedis, Lettuce, go-redis, rueidis,
   node-redis, ioredis, hiredis, Valkey GLIDE, phpredis, Predis, Relay):
   prior art only. They appear in the Prior Art of a decision, as evidence of
   what works or fails, never as the reason a behaviour is correct.

Valkey is an official source for its own features (`DELIFEQ`, `CLIENT CAPA`,
availability zones), gated by capability detection, not by product name.
Every generated artifact records the tag, the commit and the SHA-256 of each
input file, so a reviewer can see which revision a behaviour comes from.

## Consequences

### Positive

- One answer per question, with a citation that can be checked.
- A server upgrade becomes a catalog regeneration with a reviewable diff,
  not a hunt through other clients' changelogs.

### Negative

- Documentation drift has to be noticed and recorded (as with `XREAD`).
- Behaviour that only exists in one client (a convenience, a workaround)
  needs its own decision before it is adopted.

## Alternatives Considered

- **Port Predis or phpredis behaviour:** inherits the defects the studies
  documented (vague errors, prefix gaps, cluster refusals).
- **Read only the documentation:** misses data that exists only in the
  source (reply schemas, the `XREAD` flag) and drifts with every release.

## References

- RESP3 specification (`redis/redis-specifications`, `protocol/RESP3.md`);
  redis.io "Redis serialization protocol specification", "Command key
  specifications", "Command tips", "Redis cluster specification", "Sentinel
  client spec", "Client-side caching reference", "Connection URLs", "Error
  handling", "Redis error messages".
- `redis/redis` 8.12.2 `src/commands/xread.json` (key spec flag
  `INCOMPLETE`); `valkey-io/valkey` 9.2.2 `src/commands/`.
- SPEC-001 §2; ADR-006.
