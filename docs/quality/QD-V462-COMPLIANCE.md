# QD-V462-COMPLIANCE: kariricode/redis, milestone M1

- **Status: PASS** (automated gates)
- **Date:** 2026-12-17
- **Component:** kariricode/redis, unreleased: milestone M1 of SPEC-001 §18
  (protocol, command catalog, key extraction, hash slots, error table);
  kariricode/contract ^2.16 (2.16.0 locked), kariricode/exception ^2.1.11
  (2.1.11 locked)
- **Standards:** KaririCode Specification 4.6.2 §29 (gates) and §32 (supply
  chain); ARFA 1.3 level 1; OWASP ASVS 5.0 level 2
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Every automated gate of §29.1 passes locally and in CI (§1). PASS covers
the automated gates; the second review of G3 is open (§6). No score is
assigned. This is the first quality record of the package.

## 1. Gates (Specification 4.6.2 §29.1)

Measured locally on 2026-12-17 (§3).

| Gate | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Tests | `composer test` | all pass, no warning, notice, deprecation or risky test | 606 tests: unit 410, integration 157 (§2), conformance 39 | pass |
| Conformance | `composer test-conformance` | all pass | 39 tests: `ArfaConformanceTest` 31 (since 2026-12-17 it also checks one class per failure, that exceptions are built at the throw site, and that `Category::of()` reads none of them as a fault of the application's caller, ADR-027), `CodeBlockRegistryTest` 3, `CatalogProvenanceTest` 3 (the regeneration check ran against the pinned checkouts), `ScenarioTraceabilityTest` 2 | pass |
| PHPStan | `composer phpstan` | level max on `src` and `tests`, strict and PHPUnit rules, cognitive complexity ≤ 15 | 0 errors | pass |
| Psalm | `composer psalm` | level 1 on `src`, no baseline | 0 errors; two handlers in `psalm.xml`: `NoInterfaceProperties` (a Psalm 6.19 limitation, as in kariricode/nosql) and `MixedAssignment` in the parser and the map only, where mixed is the type of a RESP value; no `@psalm-suppress` in `src` | pass |
| Coding standard | `composer cs-check` | PER-CS | 0 files to fix | pass |
| Complexity | `composer complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 per method of `src`; cognitive ≤ 15 (§13) | 156 methods; no accepted breach (empty baseline) | pass |
| Mutation | `composer mutation` | MSI ≥ 80 and covered-code MSI ≥ 80 (§19.4) | 938 mutants: 902 killed, 16 timed out and 1 errored (detected), 19 escaped, each equivalent (§4); MSI 98.0 %, covered-code MSI 98.0 %, mutation code coverage 100 % | pass |
| Security | `composer security` | valid manifest and lock, no advisory, no secret | manifest and lock valid; no advisories in the lock or in `.kcode/composer.lock`; `kcode secret:scan` 0 findings (self-test ok) | pass |

Line coverage of `src` by the unit and integration suites is 100 % (536
lines, 152 methods; PCOV). `kcode spec:check` passes with two warnings, the
same as the sibling packages: kcode 1.8.0 bundles the 4.6.0 manifest, and
`@PER-CS3.0` is the accepted spelling of `@PER-CS3x0`. `kcode perf:audit`
reports 0 findings in 43 files; `kcode docs:lint` 0 issues in 34 documents;
`kcode docs:examples:run` passes the 8 examples (the README and the
docblocks of `src`).

`composer sbom` writes a CycloneDX 1.5 document: 2 runtime components
(kariricode/contract, kariricode/exception) and the 114 of the toolchain.

CI (`.github/workflows/ci.yml`) ran the same gates on GitHub's runners, run
#3 on `0394c56`: on PHP 8.4, Redis 8.12.2 and Valkey 9.2.2 built from their
tags with the commits checked, the catalog check, `composer check` (588
tests, none skipped; 866 mutants killed, 17 detected by a time-out or an
error, the same 19 escaped; covered-code MSI 97.9 %), security and the SBOM;
on PHP 8.5.13, the unit and conformance suites with the lowest dependencies
the constraints allow; and the dependency review (no vulnerable package).

The block RD 4600–4799 is claimed in `CODE-BLOCKS.md` of kariricode/exception
2.1.11 (KaririCode-PHP/exception#27). It moved from 4500–4699, every code
+100, before any release, because kariricode/rest-api claimed 4500–4599 first
(ADR-007); `CodeBlockRegistryTest` requires the row and reads it from the
installed package.
## 2. End-to-End Verification

The integration suite ran against Redis 8.12.2 and Valkey 9.2.2, the
versions the catalog was generated from, built from their tags with the
commit checked (`048c952b`, `c9494773`), on 127.0.0.1 with the debug
command on for local connections:

- `ProtocolAgreementTest` (58): every type `DEBUG PROTOCOL` emits, in RESP2
  and RESP3, on both servers; the attribute; the push a command makes
  beside its reply; the `HELLO` map; subscription pushes; binary values,
  doubles and the largest integer; a pipeline of 500 replies.
- `KeyExtractionAgreementTest` (97): the extractor against `COMMAND
  GETKEYS` for every kind of key specification and every native extractor,
  on both servers.
- `CatalogAgreementTest` (2): every command and subcommand each server
  reports (Redis 8 module commands aside) has, in the catalog, the same
  arity, the same shown flags, the same key specifications and the same
  cluster tips; every catalog entry is reported, except `SENTINEL` (Sentinel
  mode only) and `BITCONVERT`, `BITROAROP` and `SFLUSH`, which a default Redis
  8.12.2 build hides.

The suite also ran against Redis 7.0.15: 73 tests passed and 84 skipped
(Valkey unset; the catalog comparison, which needs the pinned version;
two calls whose `COMMAND GETKEYS` answer changed after 7.0). It showed the
three differences between versions the suite now names: 7.0 reports both
destinations of `GEORADIUS ... STORE a STOREDIST b` and no key for
`PFMERGE destkey`, and sends a command's own push before its reply.

## 3. Environment

PHP 8.4.28 (CLI, PCOV 1.0.13-dev for coverage), Linux x86-64; kcode 1.8.0
(SHA-256 `ceb1ad08…`), with the toolchain of `devkit.lock`: PHPUnit 11.5.56,
PHPStan 2.3.7, Psalm 6.19.1, PHP-CS-Fixer 3.95.27, Infection 0.35.10.

## 4. Equivalent mutants

Each escaped mutant leaves every observable result unchanged:

| Mutants | Where | Why no test can tell |
|---|---|---|
| 1 | `CommandCatalog::keySpec()`, `$find[1]` read as `$find[0]` for `keynum` | `(int) 'keynum'` is 0, and every `keynum` specification of both pinned sources has a key-count index of 0 |
| 3 | `OpenAggregate::streamed()` and `add()`: the count of a streamed aggregate, and the early `return false` | a streamed aggregate never completes by count; its count is never 0 after a decrement |
| 10 | `Parser::compact()` and its two calls | compaction only bounds the buffer's memory: offsets, frames and errors are the same with or without it, at any threshold |
| 4 | `KeyNumKeys::bounds()`, the bound `count - 1 - start` and `keyCount - 1` | the server's overflow guard; `KeyBounds::fits()` checks the same bound again, so moving it by one changes nothing |
| 1 | `KeywordSearch::start()`, `startFrom > 0` as `>= 0` | no specification starts at 0, and a search from 0 finds nothing in either direction |

## 5. Findings against the official sources

Comparing the first draft with the server source and the running servers
found these defects, each fixed with a regression test before this record:

1. `keynum` ignored its step: `MSETEX numkeys key value ...` (step 2) lost
   every key after the first (`src/db.c`, `getKeysUsingKeySpecs`).
2. A backward keyword search read index 1; the server stops before it.
3. A specification that does not fit the call clipped its span; the server
   drops every key and asks the command's own function.
4. An index past the arguments was an error; it yields no key, as Valkey
   decides and as Redis reaches for `PFMERGE destkey`.
5. `SORT` kept every `STORE`; the server keeps the last.
6. `MIGRATE` read the keys after `KEYS` even with a key in place, and
   `KEYS` at the end gave a descending range.
7. Valkey's conditional `EXEC` kept the keys before a malformed condition;
   the server reports none.
8. Commands whose key flags vary (`VARIABLE_FLAGS`) used their
   specifications; the server uses their own function, and Valkey's
   `GEORADIUS` keeps only the last destination.
9. A command's own push comes after its reply on the pinned versions
   (`src/networking.c`), not before.
10. The parser accepted streamed pushes and attributes; RESP3 streams
    arrays, sets and maps only. An unknown type byte now fails as soon as
    it arrives, not when its line ends.

## 6. Open items

- G3: a second reviewer.
