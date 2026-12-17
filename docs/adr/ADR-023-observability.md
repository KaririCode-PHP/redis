# ADR-023: Observability Through PSR-14 Events, Named for OpenTelemetry, and CLIENT SETINFO

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

ARFA P5 asks for a trace, metrics and a log for every operation (Spec §3),
and the studies show why a client needs them most: Predis #1618 measured 80
to 100 ms more per request after an upgrade and was closed for lack of data;
nobody could tell retries, redirects or reconnections from slow commands.
Errors without context (ADR-007) are the same problem seen from the other
side.

The ecosystem's pattern keeps components free of an observability
dependency: they dispatch PSR-14 events, and kariricode/observability bridges
turn events into spans and metrics (its `CacheBridge` and `QueueWorker` do
this for kariricode/cache and kariricode/queue). kariricode/nosql dispatches
`CommandExecuted` and `CommandFailed` (nosql ADR-013).

### Prior Art

- OpenTelemetry semantic conventions for database client spans and the Redis
  section: operation name, database index as namespace, server address and
  port, network peer, response status code, error type; command text only
  when sanitized and opted in.
- `CLIENT SETINFO lib-name` and `lib-ver` (Redis 7.2): the server shows which
  library and version a connection uses in `CLIENT LIST` and `CLIENT INFO`.
- go-redis hooks, Lettuce's command latency events, redis-py's event
  dispatcher.

## Decision

- **Events, dispatched through an optional PSR-14 dispatcher** (none
  configured, nothing is built): `CommandSucceeded`, `CommandFailed`,
  `PipelineCompleted`, `ConnectionOpened`, `ConnectionClosed`,
  `ConnectionPoisoned`, `ConnectionAbandonedAfterFork`, `TopologyRefreshed`,
  `MasterResolved`, `RetryScheduled`, `RedirectFollowed`,
  `ReadFellBackToPrimary`, `SubscriptionsRestored`, `CacheInvalidated`,
  `CacheFlushed`, `SessionConflictDetected`, `UnknownPushReceived`,
  `TlsVerificationDisabled`.
- **Fields** follow the OpenTelemetry names so a bridge maps them one to one:
  `db.system.name` (`redis`, with the server family from `HELLO` in its own
  field), `db.operation.name` (command and subcommand), `db.namespace`
  (database index),
  `server.address`, `server.port`, `db.response.status_code` (the error
  prefix), `error.type` (the exception class), duration from `hrtime()`,
  attempt and redirect counts, reply size, and the trace context the caller
  passes, if any.
- **No values, ever.** Arguments and replies are never part of an event; key
  names are off by default and, when enabled, only their prefix up to the
  first `:` (the convention kariricode/observability's `CacheBridge` uses)
  is included, so labels have bounded cardinality and carry no user data.
- **Identification.** Every connection sends `CLIENT SETINFO lib-name
  kariricode-redis` and `lib-ver <version>` (7.2 and later) in its handshake
  pipeline, and `CLIENT SETNAME` when the application names the client.
- **Logging** is optional through PSR-3, for lifecycle warnings only
  (verification disabled, a profile value overridden, a fallback taken);
  per-command logs are the bridge's job.
- **The bridge** (`RedisBridge`) is proposed for kariricode/observability; it
  subscribes to the events and opens a span per command or pipeline.

## Consequences

### Positive

- A slow request shows retries, redirects, reconnections and command time
  separately, the data predis #1618 lacked.
- The package keeps zero runtime dependency on observability code; the cost
  without a dispatcher is one null check per event site.

### Negative

- An event object per command when a dispatcher is configured; the
  instruction gate (§13.4) measures it, and applications can filter events
  in their listener.

## Alternatives Considered

- **Depend on OpenTelemetry's PHP SDK directly:** a heavy runtime dependency
  for every user, against Spec §1.1.
- **Callbacks on the client (go-redis hooks):** a second extension mechanism
  next to the PSR-14 events the ecosystem already uses.

## References

- predis #1618 (SPEC-001 §1); kariricode/nosql ADR-013;
  kariricode/observability `Integration\CacheBridge`.
- OpenTelemetry semantic conventions (database client spans, Redis);
  `redis/redis` 8.12.2 `client-setinfo.json` (7.2.0); KaririCode Spec 4.6.2
  §3 (P5), §16.3 (event names), §20 (security philosophy); ADR-007.
