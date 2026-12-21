# ADR-010: One Router for Standalone, Sentinel and Cluster, With Explicit Rediscovery Triggers

## Status

Accepted — design baseline for 1.0.0; amended 2026-12-18 (milestones M3 and M4)

## Date

2026-12-16

## Context

Failover in long-running processes is the second strongest complaint of the
study:

- predis #1693: on 3.5, Laravel Horizon with Sentinel on Kubernetes never
  recovers from a failover, because a `TypeError` in the retry path prevents
  rediscovering the primary; on 3.4.2 the same setup kept writing to the
  demoted node and received `READONLY`.
- predis #1648 and #1713; phpredis #2620 ("Timed out attempting to find data
  in the correct node!"), #2351 (an endless loop after the primary
  reconnects) and #2202 (a slot cache that breaks when the primary changes).
- After an ElastiCache failover, a Laravel application kept sending writes to
  a node that had become a replica and logged `READONLY` until restarted
  (Laracasts).
- kariricode/nosql withdrew cluster support (nosql ADR-009) because the
  drivers could not route raw commands, and resolves the Sentinel master only
  when a connection opens.

### Prior Art

- redis.io "Sentinel client spec": try each Sentinel with a short timeout;
  move the first that answers to the front; ask `SENTINEL
  get-master-addr-by-name`; verify `ROLE` on the address before using it;
  resolve again on every reconnection; distinguish "no Sentinel reachable"
  from "no Sentinel knows this master"; for replicas use `SENTINEL replicas`
  and verify `ROLE`; a pool closes every connection when the master address
  changes; a Sentinel kills client connections of a reconfigured node.
- redis.io "Redis cluster specification": `MOVED` names the slot and the new
  endpoint (an empty endpoint means "same host, this port"); a client should
  remember it and may refresh the whole map with `CLUSTER SHARDS` (the
  deprecated `CLUSTER SLOTS` on older servers); `ASK` redirects one query,
  prefixed with `ASKING`, without updating the map; unassigned slots are
  refreshed once before reporting an error; `TRYAGAIN` during resharding may
  be retried after some time.
- Lettuce's adaptive topology refresh (triggers: `MOVED`, `ASK`, persistent
  reconnects, uncovered slot, unknown node) and Valkey GLIDE's periodic
  topology checks.

## Decision

- **One `Router` interface** with three implementations, chosen by
  configuration: `StandaloneRouter`, `SentinelRouter` and `ClusterRouter`.
  The client above it never branches on the topology.
- **Sentinel** follows the client guidelines step by step, including
  promotion of the responsive Sentinel, the `ROLE` check with a short wait and
  a restart from step 1 when it fails, resolution on every reconnection, the
  two distinct errors (RD_4730 unreachable, RD_4731 unknown master), replica
  discovery with `ROLE` verification, and closing every pooled connection of
  the old address when the master changes. In worker processes, an optional
  listener subscribes to `+switch-master` on one Sentinel and invalidates the
  resolution before the next command needs it.
- **Cluster** keeps a slot map built from `CLUSTER SHARDS` (from 7.0;
  `CLUSTER SLOTS` before), stored as sorted ranges with a binary search,
  initialised from any reachable seed in random order. `MOVED` updates the
  slot at once, follows the redirect, and schedules a full refresh; `ASK`
  sends `ASKING` plus the command to the named node once and leaves the map
  alone; an empty endpoint reuses the current host. Refreshes are
  single-flight (concurrent triggers share one refresh) and rate-limited
  (no more than one per 100 ms by default), and a refresh that fails keeps the
  previous map.
- **Rediscovery triggers**, the same list for every topology:

  | Signal | Standalone | Sentinel | Cluster |
  | --- | --- | --- | --- |
  | `READONLY` on a node used as primary | surface (RD_4670) | resolve the master again, retry | refresh the map, retry |
  | `LOADING` or `MASTERDOWN` on the primary | back off, retry | resolve again | refresh |
  | connection refused or reset by a known node | reconnect | resolve again | refresh |
  | `MOVED` | n/a | n/a | update the slot, refresh |
  | more than 3 `MOVED` for one operation | n/a | n/a | refresh before continuing |
  | `CLUSTERDOWN`, an unassigned slot | n/a | n/a | refresh, back off, retry |
  | Sentinel `+switch-master`, server `CLIENT KILL` after reconfiguration | n/a | invalidate | n/a |

  Retrying after a trigger obeys ADR-012 (only commands the server did not
  execute, or read-only ones) and the operation deadline (ADR-009).
- **Failover is tested as behaviour**, not assumed: the integration suite
  kills the primary of a Sentinel group and of a cluster shard and asserts that
  writes resume within the deadline without restarting the process
  (SPEC-001 §16).

Amended 2026-12-18 (milestone M3), as built for Sentinel:

- The router answers `primary(deadline, attempt)` before each attempt and
  hears each failure through `failed()` before the retry delay; the client
  asks `canFindAnotherPrimary()` before retrying `READONLY`, which a single
  node surfaces and Sentinel answers by asking again.
- The configuration's endpoint is `Endpoint|SentinelService`, so a
  configuration names one node or one service and never both; a connection
  takes only a node (RD_4603), and the router derives the configuration of
  each node and Sentinel it reaches from the client's.
- `ROLE` is the last command of the handshake of a node a Sentinel named,
  so the check costs no round trip and a node of another role receives
  nothing of the caller's (RD_4732).
- Sentinel's `CLIENT KILL` after a reconfiguration is caught before a write:
  an idle socket the server closed is replaced before anything is sent
  (SPEC-001 §6.6), and the router asks the Sentinels again.
- A Sentinel is asked on a connection of its own, closed after the answer:
  resolutions are rare (a new client, a failover) and a socket kept for
  them would be the one most likely to be stale. An error reply from a
  Sentinel ends the search, since only the configuration can fix it.
- Deferred: replicas with read preference (ADR-013) to M4, where both
  topologies get them; the `+switch-master` listener to the subscriber
  (M5). The failover test forces a failover (`SENTINEL FAILOVER`) on a live
  group; killing a node belongs to the failover suite of M8.

Amended 2026-12-18 (milestone M4), as built for cluster:

- The cluster router answers `primary()` for the slot of a command's keys,
  or with a primary at random for a command without keys, and beside the
  shared interface `redirected()` for `MOVED` and `ASK`, `shards()` for the
  fan-outs and `firstSlots()` for the scan. A dispatcher in front of it
  applies the policies of ADR-011, so the standalone and Sentinel paths
  are unchanged.
- The signals of SPEC-001 §7.4 mark the map to read again before the next
  attempt, at most once per 100 ms; `MOVED` gives its slot to the node it
  names at once, and a fourth in one attempt reads the map before the next
  hop. A map that cannot be read again stays in use.
- The seeds come from the configuration (`ClusterSeeds`), whose endpoint is
  now `Endpoint|SentinelService|ClusterSeeds`.

## Consequences

### Positive

- The scenarios of predis #1693 and the Laracasts report recover inside the
  operation deadline, and the recovery is a tested path.
- kariricode/nosql regains cluster support by using this router (ADR-024).

### Negative

- More moving parts than a single connection; each decision is a pure
  function over the topology value (ADR-003) and tested with recorded
  traffic.

## Alternatives Considered

- **Resolve only when a connection opens (nosql 4.x):** correct after a
  reconnect, blind to a failover on a live connection.
- **Refresh the map on a timer only:** stale between ticks; triggers react to
  the event itself, a timer is kept as a backstop in workers.

## References

- predis #1693, #1648, #1713; phpredis #2620, #2351, #2202; Laracasts
  "ElastiCache failover ... READONLY"; nosql ADR-009 (SPEC-001 §1).
- redis.io "Sentinel client spec", "Redis cluster specification" ("Moved
  redirection", "ASK redirection", "Multi-keys operations", unassigned
  slots); ADR-003; ADR-009; ADR-012; ADR-024.
