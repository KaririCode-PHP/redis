# ADR-006: The Command Catalog Is Generated From the Official Source

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

A cluster client must know, for every command, which arguments are keys,
whether the command may run on a replica, whether it blocks, and how to
split or fan it out. The PHP clients hard-code this knowledge for the
commands they know and refuse the rest: Predis rejects `JSON.SET` (#1095),
`DEL` and `INFO` (drupal.org 2900947), `PING` over a cluster (WordPress
forum) and `MGET` across slots (laravel/framework PR #57651); phpredis has no
pipeline on `RedisCluster` (#1910, 18 votes) and no `SELECT` in cluster
(#2715). Hard-coded tables also go stale: Redis 8.0 to 8.12 and Valkey 8.0 to
9.2 added dozens of commands and options.

Since Redis 7.0 the server describes itself: `COMMAND INFO` returns key
specifications (where keys start and how to find the rest) and command tips
(`request_policy`, `response_policy`, `nondeterministic_output`). These are
generated from `src/commands/*.json`, which the server repository ships.

### Prior Art

- redis.io "Command key specifications": `begin_search` (`index`, `keyword`)
  and `find_keys` (`range`, `keynum`), access flags (`RO`, `RW`, `OW`,
  `RM`), `incomplete` and `variable_flags`; a client meeting an unknown
  specification can fall back to `COMMAND GETKEYS`.
- redis.io "Command tips": default routing rules, `all_nodes`,
  `all_shards`, `multi_shard` (split by slot even when the slots share a
  shard), `special`; response aggregation `one_succeeded`, `all_succeeded`,
  `agg_logical_and`, `agg_logical_or`, `agg_min`, `agg_max`, `agg_sum`.
- redis-py builds its cluster policy table from `COMMAND` at run time;
  rueidis generates builders from the same JSON files.

## Decision

- **Generated catalog.** `tools/catalog/generate.php` reads
  `src/commands/*.json` of `redis/redis` 8.12.2 and `valkey-io/valkey` 9.2.2
  (ADR-001) and writes `src/Catalog/Generated/` with one immutable entry per
  command and subcommand: canonical name, container, arity, command flags,
  ACL categories, key specifications, tips, `since`, deprecation, and the
  server families that have it with their first version (a command present in
  only one of them records that). The generator records each input file's
  SHA-256; the conformance suite fails when a generated file was edited by
  hand.
- **Key extraction** follows the key-specs algorithm exactly, including
  negative `startfrom` and `lastkey`, `limit`, and `keynum`. `not_key`
  arguments take part in slot calculation only. For specifications marked
  `incomplete` or `unknown` (Redis 8.12.2: `SORT`, `SORT_RO`, `MIGRATE`,
  `XREAD`, `XREADGROUP`, `GEORADIUS`, `GEORADIUSBYMEMBER`; Valkey 9.2.2 adds
  its conditional `EXEC`) the client uses a native extractor modelled on the
  server's own `*GetKeys` function, and otherwise asks a node with `COMMAND
  GETKEYS`. Incomplete keys are a safe lower bound for routing; the key prefix
  (ADR-015) needs the complete set or refuses the command.
- **Run-time completion.** A command absent from the catalog (a module, a
  newer server) is resolved once per server version with `COMMAND INFO` and
  cached for the process; when `COMMAND` itself is unavailable (renamed or
  denied by ACL, as some managed services do), the caller marks keys with
  `Key` and routing uses those marks (RD_4704 when neither is available in a
  cluster).
- **Hash slots** use CRC16-CCITT (XMODEM) of the key, or of the hash tag (the
  bytes between the first `{` and the first `}` after it, when non-empty),
  modulo 16384, as the cluster specification defines; the specification's
  test vector (`123456789` → `0x31C3`) is a unit test.
- **Licensing of the inputs.** Redis 8 sources are under RSALv2, SSPLv1 or
  AGPLv3 (Redis 7.2 and earlier, BSD-3); Valkey is BSD-3. The repository
  never copies the JSON files: the generator reads a local checkout of the
  pinned tags (`tools/catalog/fetch.sh`), and the committed table holds only
  the functional facts a server also returns through `COMMAND INFO` (names,
  arity, flags, key positions, tips, first versions), never summaries,
  documentation text or reply schemas. The conformance test that regenerates
  the table runs when the checkout is present and reports a skip otherwise.
- The catalog drives routing (ADR-010, ADR-011), replica eligibility
  (`READONLY` flag, ADR-013), blocking deadlines (`BLOCKING` flag, ADR-009),
  the key prefix (ADR-015) and capability checks (ADR-019).

## Consequences

### Positive

- Every official command, and every module command the server reports, is
  routable and prefixable without code changes.
- A server upgrade is a regeneration with a reviewable diff.

### Negative

- 516 entries compiled into PHP (480 commands and subcommands in Redis
  8.12.2, 451 in Valkey 9.2.2, 65 only in Redis and 36 only in Valkey);
  opcache keeps them in shared memory, and the cost is measured with the
  instruction gate (§13.4).
- Commands whose keys depend on argument contents need native extractors,
  each with its own tests.

## Alternatives Considered

- **Only run-time `COMMAND` (redis-py's model):** one extra round trip per
  connection, and no answer when `COMMAND` is renamed or denied.
- **Hand-written tables (Predis, phpredis):** the source of the refusals
  listed above.

## References

- redis.io "Command key specifications", "Command tips", "Redis cluster
  specification" (hash slot and hash tags, `CRC16` reference implementation).
- predis #1095; drupal.org 2900947; laravel/framework PR #57651; phpredis
  #1910, #2715 (SPEC-001 §1); ADR-001.
