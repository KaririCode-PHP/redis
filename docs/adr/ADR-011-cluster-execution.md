# ADR-011: Cluster Execution Follows the Command Tips; Pipelines Span Nodes

## Status

Accepted — design baseline for 1.0.0; amended 2026-12-18 (milestone M4)

## Date

2026-12-16

## Context

Applications on Redis Cluster hit the same refusals across frameworks:
Laravel queues failed with `CROSSSLOT` on ElastiCache Serverless and on every
cluster until Laravel 13.5.0 wrapped queue names in hash tags; Laravel's cache
`MGET` fails with `CROSSSLOT` on Valkey Serverless (PR #57651); Laravel Horizon
is documented as incompatible with Redis Cluster, and a fork that supports it
has about 158 thousand installs on Packagist; phpredis has no pipeline on
`RedisCluster` (#1910), and its maintainer suggests reading the replies of
several nodes at the same time. The command tips published since Redis 7.0
say how each multi-key or keyless command should run in a cluster; no PHP
client uses them.

### Prior Art

- redis.io "Command tips": keyless commands go to an arbitrary shard; keyed
  commands to the shard of their slot; `multi_shard` commands are split by
  slot ("the command must be split even if all the slots are managed by the
  same shard"), `all_shards` and `all_nodes` fan out; replies combine by the
  `response_policy` or, by default, in key order (keyed) or as one collection
  (keyless).
- redis.io "Multi-key operations": in Redis Open Source cluster mode, `MULTI`
  and `EXEC` transactions and Lua scripts are single-slot, pipelines
  single-slot per command.
- go-redis and Lettuce pipeline across nodes by grouping commands per node.

## Decision

- **Single commands** route by the slot of their keys (ADR-006); keyless ones
  by their `request_policy`, or to a random primary.
- **`multi_shard` commands** (`MGET`, `MSET`, `DEL`, `UNLINK`, `EXISTS`,
  `TOUCH`, `MSETEX` and any other with the tip) are split into one command per
  slot, sent to their nodes in parallel, and merged: replies in key order for
  `MGET`, `agg_sum` for `DEL`, `all_succeeded` for `MSET`. Atomicity is lost
  across slots, as in the server; the split is documented on each typed
  method and visible in events (ADR-023).
- **`all_shards` / `all_nodes`** fan out (`DBSIZE`, `SCRIPT LOAD`, `FLUSHALL`
  with explicit opt-in, `CONFIG SET`) and aggregate by `response_policy`
  (`agg_sum`, `agg_min`, `agg_logical_and`, `one_succeeded`,
  `all_succeeded`); `special` policies (`SCAN`, `INFO`, `KEYS`, Valkey's
  `CLUSTERSCAN`) have dedicated implementations, for example a `ClusterScan`
  cursor that walks each primary in turn.
- **Pipelines** group commands by node, write every group before reading any
  reply, read the groups node after node, and return replies in submission
  order. A `MOVED` or `ASK` inside a pipeline re-sends
  only that command; an error in one command is a `Reply\ErrorReply` at its
  position.
- **Transactions and scripts** are validated locally before sending: all keys
  of a `MULTI`/`EXEC` block or of an `EVAL`/`FCALL` must share one slot, or
  the call fails with RD_4703 naming the slots and suggesting a hash tag,
  without a round trip. `WATCH` keys belong to the same slot.
- **Sharded Pub/Sub** (`SSUBSCRIBE`, `SPUBLISH`) routes by the channel's slot
  and re-subscribes after a topology change (ADR-018).
- **Multiple databases in cluster** (Valkey 9.0 and later) are allowed when
  the server reports support; elsewhere `SELECT` with a non-zero database in
  cluster mode is a configuration error (RD_4604).

Amended 2026-12-18 (milestone M4), as built:

- The groups of a batch are read node after node once every group is
  written, not with `stream_select()`: the call waits for every reply, so
  the order of the reads changes no total time, and readiness across
  sockets would add a method to the transport port (ADR-003) for nothing.
  The connection writes (`send()`) and reads (`collect()`) in two steps for
  this (ADR-008).
- A `multi_shard` command splits by its first key specification: each part
  keeps the words before the first key, the key count where the command
  has one (`MSETEX`), its keys with the words that go with each and the
  words after the last key. Keys in one slot are one command, unsplit.
- `SCAN` is the `ClusterScan`: the primaries in the order of their first
  slots, the cursor `<first slot>-<cursor>`, which survives a failover,
  since the slot finds the primary that holds the keys now. The
  `response_policy:special` fan-outs (`INFO`, `MEMORY STATS`, `LATENCY …`)
  return each node's reply by node, and `RANDOMKEY` a non-nil reply at
  random. Other `request_policy:special` commands (`CLUSTERSCAN`,
  `HOTKEYS`) are refused (RD_4762) until they have an implementation.
- An error from any node is the call's error under every response policy
  but `one_succeeded`, carried by the connection that read it, so the
  exception names that node.
- A transaction goes to the primary of its one slot: `WATCH` by the watched
  keys, checked before it is sent; the queued keys after `$build`, before
  `MULTI`, with `UNWATCH` sent before RD_4703.
- Deferred: databases other than 0 in cluster mode (Valkey 9.0+), and
  sharded Pub/Sub, which comes with the subscriber (M5, ADR-018).

## Consequences

### Positive

- `MGET`, `DEL` and pipelines work across slots, which closes the Laravel,
  Drupal and phpredis reports above for this client and for the components
  built on it.
- Fan-out commands return what the tips specify instead of one node's
  answer.

### Negative

- A split `MSET` is not atomic; callers who need atomicity use hash tags,
  and the documentation says so where the method is described.

## Alternatives Considered

- **Refuse cross-slot work (Predis):** correct but unusable; the studies
  show users working around it with forks.
- **Send pipelines sequentially per node:** simpler, and as slow as the
  slowest node times the number of nodes.

## References

- laravel/framework PR #57651; Laravel 13.5.0 release notes (Laravel News);
  Laravel Horizon documentation; Packagist `daison/laravel-horizon-cluster`;
  phpredis #1910 (SPEC-001 §1).
- redis.io "Command tips", "Multi-key operations", "Redis cluster
  specification"; Valkey 9.0 release notes (multiple databases in cluster);
  ADR-006; ADR-018; ADR-023.

## Aggregate execution boundary (maintainer-approved amendment)

A node-local rejection or not-sent failure cannot describe the aggregate
when a sibling request was dispatched. Such a failure, and a failed merge
with a successful sibling, is RD_4707 with aggregate execution Unknown and
the original failure retained as cause. Pending connections are discarded.
The whole operation is never replayed unless independently idempotent,
regardless of the configured retry policy (SPEC-001 §8.2, §8.5, §9.1).
