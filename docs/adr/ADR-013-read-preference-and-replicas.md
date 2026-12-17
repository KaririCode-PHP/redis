# ADR-013: Read Preference, Replicas and Availability Zones

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Managed services expose replicas and charge for traffic across availability
zones, and the PHP clients cannot use them well: on ElastiCache Serverless
with Valkey, phpredis's cluster mode fails ("Couldn't map cluster key
space"), the readers listen on port 6380 and answer `MOVED` from the reader
endpoint, and without cluster mode only the primary works (phpredis #2724);
using the AWS primary and reader endpoints as a pair is an open request
(#2503); the Drupal Redis module asks for reads from replicas on ElastiCache
(drupal.org 3317492). Valkey reports the client's availability zone since 8.1
(`HELLO`) and each node's zone since 9.1 (`CLUSTER SHARDS`, `CLUSTER
SLOTS`).

Reading from a replica is only correct for commands that do not write: the
catalog knows them (`READONLY` flag, `RO` key specifications), and scripts
have read-only variants since Redis 7.0 (`EVAL_RO`, `EVALSHA_RO`, `FCALL_RO`).

### Prior Art

- redis.io "Redis cluster specification": a replica serves reads after
  `READONLY`; it redirects only for slots its primary does not serve.
- redis.io "Sentinel client spec": replicas come from `SENTINEL replicas` and
  are verified with `ROLE`.
- Valkey GLIDE: `ReadFrom.AZAffinity`; go-redis: `ReadOnly`,
  `RouteByLatency`, `RouteRandomly`; Lettuce: `ReadFrom` strategies.

## Decision

- `ReadPreference` is an enum with `Primary` (default), `PreferReplica`,
  `Replica`, `PreferSameZone` and `SameZoneOnly`; it is set per client and may
  be overridden per call.
- A command goes to a replica only when it is read-only by the catalog
  (ADR-006). Writes, `MULTI`/`EXEC`, `WATCH`, blocking commands and scripts
  other than the `_RO` variants always go to the primary, whatever the
  preference.
- The client's zone comes from configuration or from `HELLO`'s
  `availability_zone`; node zones from `CLUSTER SHARDS` (Valkey 9.1+) or from a
  static map in the configuration. Without zone data, the zone preferences
  behave like `PreferReplica` and say so once through an event.
- Replica connections send `READONLY` during the handshake (cluster) and are
  verified with `ROLE` (Sentinel).
- `Replica` with no healthy replica fails with RD_4705; `PreferReplica` falls
  back to the primary and dispatches `ReadFellBackToPrimary`.
- **Durability per operation.** A write may ask for `WAIT numreplicas
  timeout` or `WAITAOF` (7.2+) right after it, in the same round trip; the
  result reports how many replicas acknowledged it, as a value, not an
  exception (ADR-014).
- Managed reader endpoints (ElastiCache's reader port) are configured through
  the profile of ADR-022 as a replica address set, not as a second client.

## Consequences

### Positive

- Read scaling and same-zone reads without application code, with writes
  protected from going to replicas by the catalog, not by convention.

### Negative

- Replica reads can be stale; the default stays `Primary`, and the
  documentation of each preference states the consistency it gives.

## Alternatives Considered

- **A second client for reads (common practice in PHP):** the application has
  to decide per call which client to use, and nothing stops a write on the
  read client.

## References

- phpredis #2724, #2503; drupal.org 3317492 (SPEC-001 §1).
- Valkey 9.2.2 `src/commands/hello.json` (8.1.0), `cluster-shards.json`
  (9.1.0); `redis/redis` 8.12.2 `eval_ro.json`, `waitaof.json`; redis.io
  "Redis cluster specification" ("Scaling reads using replica nodes"),
  "Sentinel client spec" ("Connect to replicas"); ADR-006; ADR-014; ADR-022.
