# ADR-022: Managed-Service Profiles as Data; Failover Across Endpoints Through the Circuit Breaker

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Managed services change the rules a client relies on, and the PHP clients
learn them one issue at a time:

- ElastiCache Serverless with Valkey: cluster mode fails in phpredis, readers
  listen on port 6380, the reader endpoint answers `MOVED` (phpredis #2724);
  the primary and reader endpoints cannot be used as a pair (#2503); Predis
  discussions about ElastiCache configuration endpoints (#480, #1655).
- Laravel's queues failed with `CROSSSLOT` on ElastiCache Serverless until
  13.5.0, and its cache `MGET` on Valkey Serverless (PR #57651).
- AWS documents phpredis's persistent-connection pooling settings for
  ElastiCache; Alibaba Cloud documents connection churn (sockets in
  `TIME_WAIT`) from short-lived PHP connections.
- Redis Cloud and Redis Software announce planned maintenance to RESP3 clients
  ("smart client handoffs"): relaxed timeouts during the upgrade and
  pre-handoffs to new endpoints; seven official clients support it, no PHP
  client does.
- Active-Active and multi-region deployments rely on client-side failover
  between endpoints (Jedis, Lettuce, go-redis, redis-py, node-redis), built on
  a circuit breaker with a sliding window, health checks and failback.

### Prior Art

- redis.io "Smart client handoffs", "Client-side geographic failover".
- kariricode/circuit-breaker and the `KaririCode\Contract\Resilience`
  contracts (`CircuitBreaker`, `ManualCircuitBreaker`, `RetryPolicy`).

## Decision

- **Profiles are data, not branches.** A `Profile` bundles defaults for a
  service: topology (standalone, cluster through a configuration endpoint,
  Sentinel), TLS required, ports of reader endpoints, read preference,
  commands the service renames or denies (so the catalog does not depend on
  `COMMAND` there), and connection reuse in workers. The first release ships
  profiles for ElastiCache (cluster mode on and off, Serverless), Azure
  Managed Redis (OSS cluster policy and Enterprise policy), Google Cloud
  Memorystore (Valkey and Redis Cluster), and Redis Cloud. Each value in a
  profile cites the provider's documentation; a value nobody could verify is
  left at the client default and marked "unverified" in SPEC-001 §10.
- **A profile never hides an error.** It sets defaults; everything it sets
  can be overridden, and the resolved configuration is visible through
  `ClientConfig::describe()` (secrets redacted).
- **Smart client handoffs** are an extension point of the push router
  (ADR-004): the connection layer accepts "relax timeouts for N seconds" and
  "move to endpoint E" decisions. The wire format of the maintenance
  notifications is taken from the official specification when it is
  published in the protocol or command reference; until then the feature is
  not enabled, rather than reverse-engineered from another client.
- **Failover across endpoints** (several independent databases, ordered by
  priority) is a `MultiEndpointRouter` that wraps one router per endpoint and
  asks a `KaririCode\Contract\Resilience\CircuitBreaker` per endpoint whether
  it may be used; health checks run on the caller's schedule in PHP-FPM and on
  a timer in workers, and failback returns to the highest-priority healthy
  endpoint. kariricode/circuit-breaker is a suggested dependency; any
  implementation of the contract works.

## Consequences

### Positive

- The ElastiCache and Azure reports above become configuration, verified once
  per provider, instead of each application rediscovering them.

### Negative

- Provider behaviour changes without notice; each profile carries the date
  and source it was checked against, and SPEC-001 §16 lists the checks to
  repeat before a release.

## Alternatives Considered

- **Code paths per provider:** untestable without each provider's account,
  and invisible to the user.
- **No profiles, only documentation:** every application copies the same
  settings, and copies them differently.

## References

- phpredis #2724, #2503; predis #480, #1655; laravel/framework PR #57651;
  Laravel 13.5.0 release notes (SPEC-001 §1).
- redis.io "Smart client handoffs", "Client-side geographic failover"; AWS
  ElastiCache documentation (phpredis persistent connections); Alibaba Cloud
  documentation (`TIME_WAIT` from short-lived connections);
  kariricode/contract `Resilience\CircuitBreaker`; ADR-004; ADR-009; ADR-013.
