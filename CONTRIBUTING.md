# Contributing to KaririCode Redis

Part of the KaririCode Framework. Contributions follow **ARFA 1.3 (Level 1)**
and the **KaririCode Specification 4.8.1**. A pull request is mergeable only
when `composer check` passes.

## Requirements

- PHP 8.4+ and Composer 2
- [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`)
  1.9.1, checked against its published SHA-256; pcov or Xdebug for mutation
  testing
- For the integration suite, a Redis and a Valkey server at the versions the
  catalog describes (below)

There is no QA tool in `require-dev`, no Docker and no Makefile: kcode
installs the toolchain pinned in `devkit.php` into `.kcode/` and runs it
with the configs committed at the root (ADR-025).

```bash
git clone https://github.com/KaririCode-PHP/redis.git
cd redis
composer install     # the runtime, from composer.lock
kcode init           # the toolchain pinned in devkit.php, into .kcode/
composer check       # cs-check, phpstan, psalm, complexity, the suites, mutation
composer security    # validate, audit of both locks, secret scan
```

### Before every push

CI runs the same gate, but its checks are not required while the
organization's Actions minutes are limited, so the gate runs on your
machine before each push (ADR-025). Install the hook once per clone:

```bash
printf '#!/bin/sh\nexec composer check\n' > .git/hooks/pre-push
chmod +x .git/hooks/pre-push
```

### The servers of the integration suite

The suite runs against the servers `REDIS_ENDPOINT` and `VALKEY_ENDPOINT`
name (`tcp://127.0.0.1:6379`, `unix:///tmp/redis.sock`), and against the
TLS port `REDIS_TLS_ENDPOINT` names, whose certificate authority
`REDIS_TLS_CA` names; it skips, naming the variable, without them.
`DEBUG PROTOCOL`, `DEBUG SLEEP` and `DEBUG RELOAD` need the debug command on
for local connections, and a reload writes the dataset to the server's
folder, so each server gets its own. The catalog comparison needs the exact
versions the catalog was generated from, built from their tags, as CI does:

```bash
git clone --depth 1 --branch 8.12.2 https://github.com/redis/redis.git /tmp/redis-8.12.2
git -C /tmp/redis-8.12.2 rev-parse HEAD   # 048c952b2e2625af56ed152431a18556804a322d
make -C /tmp/redis-8.12.2 -j"$(nproc)" BUILD_TLS=yes
tools/tls/certificates.sh /tmp/tls
mkdir -p /tmp/redis-data /tmp/valkey-data
/tmp/redis-8.12.2/src/redis-server --port 6379 --save '' --appendonly no --dir /tmp/redis-data \
  --tls-port 6390 --tls-cert-file /tmp/tls/server.crt --tls-key-file /tmp/tls/server.key \
  --tls-ca-cert-file /tmp/tls/ca.crt --tls-auth-clients no \
  --enable-debug-command local --daemonize yes

git clone --depth 1 --branch 9.2.2 https://github.com/valkey-io/valkey.git /tmp/valkey-9.2.2
git -C /tmp/valkey-9.2.2 rev-parse HEAD   # c949477343c6fcdd984530d905f8b73f35951da8
make -C /tmp/valkey-9.2.2 -j"$(nproc)" BUILD_TLS=no
/tmp/valkey-9.2.2/src/valkey-server --port 6380 --save '' --appendonly no --dir /tmp/valkey-data \
  --enable-debug-command local --daemonize yes

REDIS_ENDPOINT=tcp://127.0.0.1:6379 VALKEY_ENDPOINT=tcp://127.0.0.1:6380 \
REDIS_TLS_ENDPOINT=tcp://127.0.0.1:6390 REDIS_TLS_CA=/tmp/tls/ca.crt composer test-integration
```

### The command catalog

`src/Core/Catalog/Generated/CommandTable.php` is generated; never edit it.
To move to new server versions, change the tags in `tools/catalog/fetch.sh`,
then:

```bash
tools/catalog/fetch.sh                                   # sparse checkouts in build/sources/
composer catalog -- build/sources/redis build/sources/valkey
composer test-conformance                                # the table matches its sources
```

The generator commits facts only (arity, flags, key specifications, tips,
versions), never the text of the sources, whose licences differ by version
(ADR-006).

## Quality Gates

| Gate | Command | Must report |
|---|---|---|
| Tests | `composer test` (`kcode test --testsuite=unit` for one suite) | OK, no warnings, notices, risky tests or deprecations |
| Conformance | `composer test-conformance` | OK |
| PHPStan, level max, strict and PHPUnit rules | `composer phpstan` | `[OK] No errors` |
| Psalm, error level 1 | `composer psalm` | `No errors found!` |
| PER Coding Style | `composer cs-check` (`composer cs-fix` to apply) | 0 files to fix |
| Complexity (§13) | `composer complexity` (`kcode complexity`) | cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4; `tools/complexity-baseline.json` may only shrink |
| Mutation testing | `composer mutation` | MSI ≥ 80 and covered MSI ≥ 80 |
| Algorithmic cost (§13.3) | `composer perf-audit` | 0 findings |
| Instruction counts (§13.4) | `composer perf-cachegrind`, with Valgrind, OPcache loaded and `opcache.file_update_protection=0` | every lane `passed`; on another PHP build than the baseline's (8.4.28) a lane is undecided, so CI only runs each lane to check its total (ADR-028) |
| Security | `composer security` (`kcode secret:scan`) | valid manifest and lock, no advisories in either lock, no secrets |
| SBOM | `composer sbom` (`kcode sbom`) | CycloneDX 1.5 written to `sbom.cdx.json` |

A surviving mutant is either killed with a test or documented as equivalent
in the quality record.

## Code Standards

1. `declare(strict_types=1)` in every file; one class, interface, enum or
   trait per file, in the folders of Spec §31 (`Contract`, `Enum`,
   `ValueObject`, `Configuration`, `Core`, `Exception`).
2. Concrete classes are `final`; values are `final readonly`. The only
   mutable state is the parser's buffer, its open aggregates and the
   catalog's memo, and the conformance suite lists it.
3. No `toArray()`/`fromArray()`/`jsonSerialize()`, no getters without logic
   (public readonly properties instead), no Manager/Helper/Util names, no
   duck typing (`method_exists()` and its kin), no `object` parameters.
4. The official sources decide behaviour (ADR-001): the RESP
   specifications, the redis.io documentation and the server source at the
   pinned tags. A change cites the line it follows; other clients are prior
   art only.
5. Every exception carries a code from block RD 4600–4799, implements
   `Exception\RedisException` and belongs to one kariricode/contract family
   through its kariricode/exception base (ADR-007); `src` throws no SPL
   exception, and messages never contain values, keys or credentials. The
   family is Runtime, DeadlineExceeded or Configuration, never a fault of
   the application's caller, and each class is one failure whose named
   constructors state the rule with a fixed text (ADR-027).
6. Patterns anchor with `\A` and `\z`; comparisons are strict.
7. Calls with three or more arguments name them (Spec §30); methods take at
   most four parameters; `array_find`, `array_any` and `array_all` replace
   manual searches.

### Documentation

- Every type has a docblock with its role, preconditions, thread safety,
  side effects, an example, references and one compatibility tier
  (`@api`, `@experimental` or `@internal`) (Spec §17, §32.3).
- No tautological docs ("Gets the…", "Represents a…") and no
  `{@inheritDoc}`.

### Testing

- Every behaviour change comes with a test; every bug fix with a regression
  test, and the defect is reproduced on the previous code first.
- The unit suite needs no server. The integration suite checks the same
  behaviour against the servers above: what the server answers is the final
  word on what the specification means.
- Build exceptions and configured values inside a test, not in a data
  provider, so coverage and mutation testing attribute them to it.

## Architecture Decisions

Read `docs/adr/` before structural changes. New decisions get an ADR named
`ADR-NNN-title.md` with the sections Status, Date, Context, Decision,
Consequences, Alternatives Considered and References.

## Pull Request Process

1. Branch from `main`.
2. Write the failing test first.
3. Implement, then run `composer check` (the `pre-push` hook runs it again).
4. Add an entry under `[Unreleased]` in `CHANGELOG.md`.
5. Reference the ADRs and SPEC-001 sections your change touches.
