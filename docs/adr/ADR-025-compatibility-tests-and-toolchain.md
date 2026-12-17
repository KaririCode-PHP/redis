# ADR-025: Compatibility Promise, Server Matrix and Tests That Prove Behaviour

## Status

Accepted — design baseline for 1.0.0; amended 2026-12-16 (milestone M1)

## Date

2026-12-16

## Context

Regressions in minor releases are among the strongest complaints of the
study: phpredis 6.1.0 changed the handling of the `"0"` cursor in `zScan` and
the return type of `exec()`, which broke Laravel's `RedisStore` (#2562, 24
comments, 9 votes; users ask for such changes to wait for 7.0), and 6.0 had
already broken `expire` (#2383, #2385); Predis 2.4 opened thousands of
connections in cluster and Sentinel setups (#1539), 3.x broke `AUTH` (#1534,
#1543) and `XADD` (#1553), and an upgrade added 80 to 100 ms per request
(#1618). The CRLF injection of Predis 3.0 to 3.2 (CVE-2026-84372) passed every
existing test.

### Prior Art

- KaririCode Spec §32.3: tiers `@api`, `@experimental`, `@internal`; what a
  minor release may not change; deprecation over at least one minor release.
- Spec §19: unit, integration and conformance suites; mutation score of at
  least 80%; coverage floors; property-based tests for invariants.
- Spec §13.4: instruction counts gated against a committed baseline, speed
  claims only from times measured in one run.
- The ecosystem's tooling rule (Spec §19.6, E-050; nosql ADR-011): no
  `require-dev` for tools, no Docker, no Makefile; the toolchain runs through
  KaririCode Devkit (`kcode`), and the organization's checks run locally
  before push, because its GitHub Actions minutes are limited.

## Decision

- **Promise.** SemVer over the `@api` surface (§32.3). Within a major
  version, the PHP type of every typed command's result, the meaning of
  `null`, the exception class and code for each cause, and the event names
  and fields do not change. A behaviour fix that changes a result is a major
  release, or a new opt-in option until the next major. Message texts,
  performance and the generated catalog's internal layout are outside the
  promise and the README says so.
- **Supported versions.** PHP 8.4 and 8.5. Servers: Redis 6.2, 7.2, 7.4 and
  the two newest 8.x minors; Valkey 7.2, 8.1 and the newest 9.x. Below Redis
  6.2 the client still speaks RESP2 but makes no promise (no `RESET`, no
  `XAUTOCLAIM`).
- **Test suites** (`tests/`):
  - `Unit` — pure layers (protocol, catalog, decisions, state machines) and
    connections over `RecordedTransport` (ADR-003);
  - `Integration` — against real servers of the matrix, including a Sentinel
    group and a six-node cluster; failover tests kill a primary and assert
    recovery within the deadline (ADR-010);
  - `Conformance` — the Spec's rules (antipatterns, tiers, mutable statics,
    fail-closed catches) plus this package's own: every code of the error
    table has a class and a test, every generated file matches its source
    hash, every typed command returns the same shape on RESP2 and RESP3;
  - `Property` — encoder and parser round trips split at every byte, the
    fuzz corpus of ADR-005, slot calculation against the specification's
    vectors.
- **Recorded traffic** from each server of the matrix is committed as
  fixtures (`tests/Fixtures/traffic/`), refreshed by a script, so unit tests
  check behaviour against what real servers send.
- **Behaviour contracts for consumers.** The cache, lock, queue and session
  semantics the ecosystem depends on (ADR-024) have their own suite in this
  repository, so a change that would break kariricode/cache or
  kariricode/queue fails here first.
- **Toolchain.** No QA tool in `require-dev`, no Docker, no Makefile.
  `devkit.php` pins PHPUnit, PHPStan (with strict rules and cognitive
  complexity), Psalm, PHP-CS-Fixer and Infection; `composer check` runs the
  gate through `kcode`; a committed `pre-push` hook runs it before every push.
  Servers for the integration suite are started by `tools/servers.sh` from
  local binaries; the suite skips, and says which server it missed, when a
  binary is absent.
- **Performance** has benchmarks for the parser, the encoder, slot
  calculation and a pipeline of 1,000 commands, gated by instruction counts
  (§13.4); any speed comparison with another client is a ratio of times from
  one run, with its method.

Amended 2026-12-16 (milestone M1):

- Three suites, not four. The property-style cases (every split of a frame,
  the malformed frames of ADR-005, slot calculation against the
  specification's vectors) live in `Unit`, as SPEC-001 §16 records.
- Live servers instead of recordings. The integration suite compares the
  parser with `DEBUG PROTOCOL`, key extraction with `COMMAND GETKEYS` and
  the catalog with `COMMAND`, on servers built from the pinned tags, so a
  server change shows up in the next run instead of hiding behind a fixture.
  It reads the servers from `REDIS_ENDPOINT` and `VALKEY_ENDPOINT` and skips,
  naming the variable, when one is unset; CI builds both from source with
  the commit checked, and CONTRIBUTING shows the same build, so there is no
  `tools/servers.sh`.
- The `pre-push` hook is installed by each contributor (CONTRIBUTING), not
  committed: CI runs the same gate, but its checks are not required while
  the organization's Actions minutes are limited.

## Consequences

### Positive

- The regressions of the study (changed return types, changed cursors,
  connection explosions) are caught by suites that run before every push.

### Negative

- The integration matrix needs several server binaries on the developer's
  machine; the suite reports what it skipped instead of failing silently.

## Alternatives Considered

- **CI-only integration tests:** the organization's Actions minutes are
  limited, and a gate that does not run before push is not a gate.
- **Docker Compose for servers:** excluded by the ecosystem rule.

## References

- phpredis #2562, #2383, #2385; predis #1539, #1534, #1543, #1553, #1618;
  GHSA-w6f5-v2h6-g786 (SPEC-001 §1).
- KaririCode Spec 4.6.2 §13.4, §19, §29, §32.3; kariricode/nosql ADR-011
  (toolchain through kcode); ADR-003; ADR-005; ADR-010; ADR-024.
