# ADR-018: Pub/Sub, Sharded Pub/Sub and Pushes; the Async Transport Is a Separate Package

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

The Pub/Sub complaints of the study are about what happens after the first
message: clue/reactphp-redis does not resubscribe after a reconnect (#55) and
loses errors before they reach the caller (#79, #92); Predis's Pub/Sub
consumer fails on fragmented messages (#1798) and stays on the first node of
a cluster (#1799); with RESP3, a push in the middle of command replies shifts
every later reply (#1791). Sharded Pub/Sub
(Redis 7.0) needs routing by channel slot, which no PHP client does
correctly.

The asynchronous PHP clients (amphp/redis, clue/reactphp-redis) exist
because a Pub/Sub listener or a fan-out of many commands wants an event loop,
and the ecosystem has its own (kariricode/eventloop, kariricode/async).

### Prior Art

- RESP3 specification, "Push type": pushes come only at the top level and do
  not reorder replies; a synchronous client may loop and return each message
  or reply in turn.
- redis.io "Redis cluster specification": a shard message must be sent to a
  node that owns the slot of the shard channel.
- redis-py's `PubSub` resubscribes on reconnect; node-redis keeps
  subscriptions per connection and replays them.

## Decision

- **A `Subscriber`** owns a dedicated connection (RESP3 or RESP2), separate
  from the command connections, and exposes `subscribe`, `psubscribe`,
  `ssubscribe` and their opposites plus `listen(?Deadline)`, a generator of
  `Message` values (kind, channel, pattern, payload). Confirmations are
  checked, never returned as messages.
- **Resubscription.** The subscriber keeps its subscription set as a value;
  after any reconnect, failover or topology change it opens a new connection
  and replays the set before yielding again, dispatching
  `SubscriptionsRestored` (ADR-023). Messages published during the gap are
  lost, as Pub/Sub defines; Streams are the answer when loss is unacceptable
  (ADR-021).
- **Sharded Pub/Sub** groups `SSUBSCRIBE` channels by slot and node, keeps one
  connection per node, and moves a channel's subscription when its slot
  moves (`MOVED` on `SSUBSCRIBE`, or a `sunsubscribe` push the server sends
  when the slot migrates).
- **Liveness.** In `listen()`, a connection silent for longer than its
  health interval receives `PING` (allowed in subscribed mode); no answer
  within the read timeout poisons it and triggers resubscription.
- **Push routing** on command connections (RESP3) stays in the
  `PushRouter` of ADR-004: invalidations to the client-side cache, unknown
  kinds to an event.
- **The async transport** is a separate package, `kariricode/redis-async`
  (ARFA level 2), that implements `Transport` over kariricode/eventloop and
  reuses the protocol, catalog, connection and routing layers (ADR-003). The
  core package declares ARFA level 1 and has no event-loop dependency.

## Consequences

### Positive

- A listener survives failovers without application code, and sharded
  channels follow their slots.

### Negative

- One extra connection per subscriber (per node for sharded Pub/Sub); this is
  what keeps command connections free of subscription state.

## Alternatives Considered

- **Subscriptions on command connections (RESP3 allows it):** a long-lived
  subscription then pins a pooled command connection; kept possible for short
  scopes, not the default.
- **Async in the core:** forces an event-loop dependency on every PHP-FPM
  application (Spec §4, level 1 has no external runtime dependency).

## References

- clue/reactphp-redis #55, #79, #92; predis #1791, #1798, #1799 (SPEC-001
  §1).
- RESP3 specification ("Push type"); redis.io "Redis cluster specification"
  (sharded Pub/Sub), "Pub/Sub"; KaririCode Spec 4.6.2 §4; ADR-003; ADR-004;
  ADR-021; ADR-023.
