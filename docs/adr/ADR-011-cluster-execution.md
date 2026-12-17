# ADR-011: Cluster Execution Follows the Command Tips; Pipelines Span Nodes

## Status

Accepted — design baseline for 1.0.0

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
  reply, read the groups with `stream_select()` across sockets, and return
  replies in submission order. A `MOVED` or `ASK` inside a pipeline re-sends
  only that command; an error in one command is a `Reply\ErrorReply` at its
  position.
- **Transactions and scripts** are validated locally before sending: all keys
  of a `MULTI`/`EXEC` block or of an `EVAL`/`FCALL` must share one slot, or
  the call fails with RD_4603 naming the slots and suggesting a hash tag,
  without a round trip. `WATCH` keys belong to the same slot.
- **Sharded Pub/Sub** (`SSUBSCRIBE`, `SPUBLISH`) routes by the channel's slot
  and re-subscribes after a topology change (ADR-018).
- **Multiple databases in cluster** (Valkey 9.0 and later) are allowed when
  the server reports support; elsewhere `SELECT` with a non-zero database in
  cluster mode is a configuration error (RD_4504).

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
