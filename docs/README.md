# KaririCode Redis — documentation

This directory holds the design of `kariricode/redis`: the specification of
the client and the decision records behind it. Start with SPEC-001 for what
the client does, and read an ADR when you need to know why.

## Specification

- [SPEC-001 — Client specification](spec/SPEC-001-redis-client.md): scope and
  traceability to the community's needs, sources of truth, layers, protocol,
  catalog, connections, topologies, execution, errors, configuration,
  security, observability, modules, ecosystem interface points, scenario
  catalog, verification, compatibility and milestones.

## Quality record

- [QD-V4110-COMPLIANCE](quality/QD-V4110-COMPLIANCE.md): the development
  branch through milestone M3 against Specification 4.11.0. No version is released yet.
- [QD-V4103-COMPLIANCE](quality/QD-V4103-COMPLIANCE.md): the review of the
  development branch through milestone M3 against Specification 4.10.3, and what
  is still open.
- [QD-V480-COMPLIANCE](quality/QD-V480-COMPLIANCE.md): the gates of
  milestone M3 on Specification 4.8.1 and Devkit 1.9.1, the instruction
  lanes, the end-to-end runs and the findings against the official sources.
- [QD-V462-COMPLIANCE](quality/QD-V462-COMPLIANCE.md): the gates of
  milestone M1, the end-to-end runs against Redis 8.12.2 and Valkey 9.2.2,
  the equivalent mutants and the defects the official sources revealed.

## Architecture decision records

| ADR | Decision |
| --- | --- |
| [ADR-001](adr/ADR-001-sources-of-truth.md) | Sources of truth and their precedence |
| [ADR-002](adr/ADR-002-a-pure-php-core.md) | A pure-PHP core that speaks RESP itself |
| [ADR-003](adr/ADR-003-sans-io-layers.md) | Sans-I/O layers; only transports touch sockets |
| [ADR-004](adr/ADR-004-resp3-first.md) | RESP3 first through `HELLO`, RESP2 as fallback, one reply model |
| [ADR-005](adr/ADR-005-bounded-parser-and-safe-encoder.md) | A strict, bounded, incremental parser and an encoder that cannot inject |
| [ADR-006](adr/ADR-006-command-catalog-from-the-official-source.md) | The command catalog is generated from the official source |
| [ADR-007](adr/ADR-007-one-exception-per-cause.md) | One exception per cause, coded, with diagnostics and retry advice |
| [ADR-008](adr/ADR-008-connection-lifecycle.md) | Connection lifecycle: discard on any doubt, `RESET` on reuse, guard the owner process |
| [ADR-009](adr/ADR-009-deadlines-and-blocking-commands.md) | Deadlines, not just timeouts; blocking commands set their own read budget |
| [ADR-010](adr/ADR-010-topology-and-rediscovery.md) | One router for standalone, Sentinel and cluster, with explicit rediscovery triggers |
| [ADR-011](adr/ADR-011-cluster-execution.md) | Cluster execution follows the command tips; pipelines span nodes |
| [ADR-012](adr/ADR-012-retries.md) | Retry only what the server did not run, or what only reads |
| [ADR-013](adr/ADR-013-read-preference-and-replicas.md) | Read preference, replicas and availability zones |
| [ADR-014](adr/ADR-014-expected-outcomes-are-results.md) | Expected outcomes are Result objects, not exceptions |
| [ADR-015](adr/ADR-015-values-codecs-and-the-key-prefix.md) | Values are bytes; codecs and the key prefix are explicit and client-neutral |
| [ADR-016](adr/ADR-016-credentials-tls-and-the-dsn.md) | Credentials providers, re-authentication, TLS and the DSN |
| [ADR-017](adr/ADR-017-client-side-caching.md) | Client-side caching over RESP3 tracking |
| [ADR-018](adr/ADR-018-pubsub-pushes-and-the-async-transport.md) | Pub/Sub, sharded Pub/Sub and pushes; the async transport is a separate package |
| [ADR-019](adr/ADR-019-compare-and-set-locks-and-leases.md) | Compare-and-set without Lua where the server has it; locks and leases |
| [ADR-020](adr/ADR-020-session-handler.md) | A session handler that locks only writers |
| [ADR-021](adr/ADR-021-streams-consumer.md) | A streams consumer for reliable queues |
| [ADR-022](adr/ADR-022-managed-services-and-failover-across-endpoints.md) | Managed-service profiles; failover across endpoints through the circuit breaker |
| [ADR-023](adr/ADR-023-observability.md) | Observability through PSR-14 events and `CLIENT SETINFO` |
| [ADR-024](adr/ADR-024-ecosystem-interface-points.md) | Ecosystem interface points and the proposed contract port |
| [ADR-025](adr/ADR-025-compatibility-tests-and-toolchain.md) | Compatibility promise, server matrix and tests |
| [ADR-026](adr/ADR-026-typed-commands-and-generated-builders.md) | Typed commands where the shape matters, generated builders for the rest |
| [ADR-027](adr/ADR-027-one-class-per-failure-in-the-family-of-whoever-must-act.md) | One class per failure, in the family of whoever must act; corrects ADR-007 and ADR-012 |
| [ADR-028](adr/ADR-028-instruction-lanes-for-the-request-path.md) | Instruction lanes for the parser, the encoder, the hash slot and a pipeline |
