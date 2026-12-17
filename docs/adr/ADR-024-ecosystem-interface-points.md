# ADR-024: Ecosystem Interface Points, and a Contract Port Extracted Only When a Second Implementation Needs It

## Status

Accepted for the interface points — design baseline for 1.0.0.
Proposed for the `kariricode/contract` port (needs the author's decision).

## Date

2026-12-16

## Context

Five components of the ecosystem talk to Redis today, each through ext-redis
or its own driver pair, and each re-implements the same translations
(ADR-002). Others would use Redis if a client were part of the ecosystem
(tenancy prefixes, observability bridges, runtime-aware connection reuse,
real-time fan-out). The question is where each seam lies, and whether the
seam is a type of this package or an interface in `kariricode/contract`,
where the ecosystem moves interfaces shared between components.

### Prior Art

- `kariricode/contract` holds capability interfaces that components implement
  (`Resilience\CircuitBreaker`, `Resilience\RetryPolicy`,
  `Logging\Logger`, `Serializer\Serializer`, `Context\ContextStorage`).
- kariricode/observability bridges events of other components into metrics
  and traces without those components depending on it.
- kariricode/nosql's `RedisConnection` is a driver port with two
  implementations (phpredis, Predis).

## Decision

- **The seams**, each owned by the consuming component, which depends on
  this package through `suggest` (never `require`), so ext-redis users are not
  forced to switch:

  | Component | Today | Seam | With this package |
  | --- | --- | --- | --- |
  | kariricode/nosql | phpredis and Predis drivers; cluster withdrawn (nosql ADR-009) | its `RedisConnection` driver port | a third driver, `KaririRedisConnection`, brings cluster, RESP3 and Sentinel failover to the Key-Value family |
  | kariricode/cache | `RedisAdapter implements CacheAdapter` over `\Redis` | `CacheAdapter` | an adapter over `Client`, `MGET`/`UNLINK` split across slots, optional client-side cache as L1 (ADR-017) |
  | kariricode/queue | `RedisDriver implements QueueDriver` over `\Redis` (sorted sets, hashes, Lua) | `QueueDriver` | the same driver over `Client`, and a streams driver on `StreamConsumer` (ADR-021) |
  | kariricode/rate-limiter | `RedisStore implements RateLimitStore`, `EVALSHA` with `NOSCRIPT` fallback | `RateLimitStore` | the store over the script helper, routed by `KEYS[1]` in a cluster |
  | kariricode/circuit-breaker | `RedisStateStore implements StateStore`, Lua compare-and-set | `StateStore` | native compare-and-set where the server has it (ADR-019) |
  | kariricode/tenancy | `CacheTenantBridge` prefixes cache keys | the key prefix (ADR-015) | a per-tenant `Client::withPrefix()` that covers every command, not only cache calls |
  | kariricode/observability | bridges for cache and queue events | PSR-14 events (ADR-023) | a `RedisBridge` producing spans and metrics |
  | kariricode/runtime | drivers for PHP-FPM, FrankenPHP, RoadRunner, Swoole; worker events | connection reuse policy (ADR-008) | close or reset connections on worker recycle; fork guard is built in |
  | kariricode/eventloop, kariricode/async | event loop and Fibers | `Transport` (ADR-003) | `kariricode/redis-async` (ADR-018) |
  | kariricode/websocket, kariricode/sse, kariricode/notification | in-process fan-out | `Subscriber` (ADR-018) | cross-instance fan-out through Pub/Sub or sharded Pub/Sub |
  | kariricode/serializer | value encoding | `Codec` (ADR-015) | codecs for the cache, session and lock modules |
  | kariricode/configurator, kariricode/dotenv | configuration and secrets | DSN and options (ADR-016) | `ClientConfig::fromDsn()` from a secret, never logged |
  | kariricode/dependency-injection, kariricode/container | service providers | a `RedisServiceProvider` | named clients registered once per application |
  | kariricode/exception, kariricode/error-handling | families and `Category` | coded exceptions (ADR-007) | edges map Redis failures without knowing this package |

- **No contract change in 1.0.** Consumers type-hint
  `KaririCode\Redis\Client`. A port in `kariricode/contract` is extracted when
  a second implementation needs it, which nosql's phpredis and Predis drivers
  would be the first to supply. The proposal, for the author's decision
  (Spec E-043 leaves the naming of contract interfaces open): a
  `KaririCode\Contract\KeyValue\CommandRunner` with `run(Command): mixed`,
  `pipeline(Command ...)`, `transaction(Command ...)` and `script(Script, keys,
  arguments)`, plus the `Command` and `Script` value interfaces it needs.
- **Order of adoption** (each a pull request in its own repository): nosql
  driver, cache adapter, rate-limiter store, circuit-breaker store, queue
  driver, observability bridge, tenancy prefix, runtime hooks.

## Consequences

### Positive

- One client, one set of Redis behaviours for the whole ecosystem, and a
  migration that each component makes at its own pace.

### Negative

- Until the contract port exists, a consumer that wants both ext-redis and
  this client keeps two adapters.

## Alternatives Considered

- **Put the port in `kariricode/contract` now:** freezes a `Command` and reply
  model before the first release has been used by anyone.
- **Make consumers `require` this package:** forces a client change on users
  who are happy with ext-redis.

## References

- kariricode/nosql `Contract\KeyValue\RedisConnection`, ADR-009;
  kariricode/cache `Adapter\RedisAdapter`; kariricode/queue
  `Driver\RedisDriver`; kariricode/rate-limiter `Core\Store\RedisStore`;
  kariricode/circuit-breaker `Storage\RedisStateStore`; kariricode/tenancy
  `Bridge\CacheTenantBridge`; kariricode/observability
  `Integration\CacheBridge`; kariricode/runtime drivers.
- KaririCode Spec 4.6.2 §16.3 and E-043; ADR-002; ADR-003; ADR-007; ADR-008;
  ADR-015; ADR-016; ADR-017; ADR-018; ADR-019; ADR-021; ADR-023.
