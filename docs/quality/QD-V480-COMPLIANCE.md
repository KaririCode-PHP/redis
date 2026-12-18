# QD-V480-COMPLIANCE: kariricode/redis, milestone M2

- **Status: PASS** (automated gates)
- **Date:** 2026-12-18
- **Component:** kariricode/redis, unreleased: milestone M2 of SPEC-001 §18
  (connections, the handshake, deadlines, the standalone client, typed core
  commands, pipelines, transactions and scripts); kariricode/contract ^2.16
  (2.16.0 locked), kariricode/exception ^2.1.11 (2.1.11 locked)
- **Revision measured:** `a35671d` (pull request #4)
- **Standards:** KaririCode Specification 4.8.1 §29 (gates) and §32 (supply
  chain); ARFA 1.3 level 1; OWASP ASVS 5.0 level 2
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Every automated gate of §29.1 passes locally on `a35671d` and in CI (§1,
§2). PASS covers the automated gates; the content criteria of G2, the
second review of G3 and the release gate of §24 are open (§7). No score is
assigned. Milestone M1's record is [QD-V462](QD-V462-COMPLIANCE.md).

## 1. Gates (Specification 4.8.1 §29.1)

Measured locally on 2026-12-18 with Devkit 1.9.1 (§4).

| Gate | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max on `src`, `tests` and `tools/quality`, strict and PHPUnit rules, cognitive complexity ≤ 15, no baseline | 0 errors | pass |
| Code style | `composer cs-check` | `@PER-CS3x0`, 0 files to fix | 0 of 225 files | pass |
| Complexity | `composer complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 per method; cognitive ≤ 15 (§13.1) | 880 methods within the budgets of Specification 4.8.1; no accepted breach (empty baseline); 18 soft warnings (§1.1) | pass |
| Algorithmic cost | `composer perf-audit` | no finding of §13.3 outside the audit baseline, no stale entry | 0 findings in 159 files, no audit baseline. `KC-PERF-007`, new in Devkit 1.9.0, had found two in `KeyExtractor::extract()`, fixed in `a35671d` | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1 % of its baseline (§13.4) | 8 lanes passed, each equal to its baseline (§1.2) | pass |
| Tests | `composer test` | every suite passes; no failure, error, warning, notice, deprecation or risky test | 1,639 tests, 53,633 assertions: unit 1,357, integration 242 (§3), conformance 40; none skipped | pass |
| Coverage | `kcode test --coverage` (PCOV), unit and integration suites | `Core` ≥ 90 %, the rest ≥ 80 % (§19.5) | `src` 99.96 % of lines (2,266 of 2,267), `Core` 100 % (1,417 lines), 724 of 725 methods (§1.3) | pass |
| Mutation | `composer mutation` | MSI ≥ 80 and covered-code MSI ≥ 80 (§19.4) | 3,347 mutants: 3,142 killed, 149 errored and 32 timed out (detected), 24 escaped, each equivalent (§5); MSI 99.28 %, covered-code MSI 99.28 %, mutation code coverage 100 % | pass |
| Conformance | `composer test-conformance` | all pass (§29.2) | 40 tests: `ArfaConformanceTest` 32, which now also checks that names keep the promise of their declarations (E-089) and reads the record of the declared version (§29.4); `CodeBlockRegistryTest` 3, `CatalogProvenanceTest` 3, `ScenarioTraceabilityTest` 2 | pass |
| Type coverage | `composer psalm` | `errorLevel` 1 on `src`, no baseline | 0 errors; types inferred for 99.87 % of the code; the two handlers of M1 in `psalm.xml`; no `@psalm-suppress` in `src` | pass |
| Security | `composer security` | valid manifest and lock, no advisory, no secret | manifest and lock valid; no advisory in `composer.lock` or `.kcode/composer.lock`; `kcode secret:scan` 0 findings, self-test ok | pass |

`kcode spec:check` passes its 8 checks with no warning against the 4.8.1
manifest Devkit 1.9.1 bundles (`KaririCode-PHP/specification@9bc7283`).
`kcode docs:lint` finds 0 issues in 36 documents, and `kcode
docs:examples:run` passes the 36 examples of the README and the docblocks
of `src` (one more is illustrative and not run). `composer sbom` writes 116
components (2 runtime, 114 of the toolchain) and 217 dependency edges, the
same document as at `56c31cf`.

### 1.1 Soft budgets

`kcode complexity` warns about 18 types with more than 10 public methods,
the soft budget of §13.1. Each count is the protocol's:

| Types | Public methods | Why |
|---|---|---|
| the seven command contracts and the seven traits that implement them | `StringCommands` 17, `KeyCommands` 20, `HashCommands` 28, `ListCommands` 23, `SetCommands` 19, `SortedSetCommands` 26, `ServerCommands` 14, the same for each trait | one method per Redis command of the family (ADR-026) |
| `ReplyShape` | 29 | one reader per shape a typed command documents |
| `ArgumentRefusedException`, `MalformedFrameException`, `InvalidOptionException` | 17, 15, 14 | one named constructor per rule (ADR-027) |

### 1.2 Instruction lanes

`composer perf-cachegrind` on PHP 8.4.28 with OPcache loaded and
`opcache.file_update_protection=0`, Valgrind 3.22.0, against
`tools/quality/devkit-instructions.json`, measured on the same build
(ADR-028). Each count is the instructions of one steady pass, after one
warm-up pass; the cycle collector did not run.

| Lane | One pass | `opcache` | `jit` | Result |
|---|---|---:|---:|---|
| `parser` | a list of 1,000 strings, a map of 100 fields, 100 doubles, 100 integers and a list of 100 pairs, in reads of 8 KiB | 14,496,769 | 11,527,006 | passed, +0.00 % |
| `encoder` | 1,000 commands built and encoded as one write | 20,209,710 | 16,252,254 | passed, +0.00 % |
| `hash-slot` | the slots of 10,000 keys, half with a hash tag | 55,882,946 | 21,343,964 | passed, +0.00 % |
| `pipeline` | `Client::pipeline()` with 1,000 commands and a recorded transport | 42,035,565 | 35,194,201 | passed, +0.00 % |

The evidence of `kcode perf:cachegrind --json` (performance-evidence-1.0)
ends `passed`, with the SHA-256
`e1f4d67b77c5e3e6a04529644eb24efaf985c4119c79cf10aa752239de8cd64e`.
Without the OPcache setting, the first lane moved by 277,407 instructions
(1.9 %) between two runs (§6, finding 6).

### 1.3 Coverage

PCOV 1.0.13-dev over the unit and integration suites (1,599 tests), each
line counted for the classes its test names with `#[CoversClass]`. The one
line not run is the refusal in `TlsOptions` of TLS without `ext-openssl`,
which no suite reaches while PHP has the extension; its mutant is
equivalent for the same reason (§5). Before `a35671d` added their tests,
the figure was 99.21 %: `ServerInfo` and the replies of `EXEC` ran in tests
that did not name them, and an `XREAD` with neither `BLOCK` nor `STREAMS`
in none.

## 2. CI

CI ran the same gates on GitHub's runners, [run 31](https://github.com/KaririCode-PHP/redis/actions/runs/50313362586)
on `a35671d`, with kcode 1.9.1 checked against its SHA-256:

- on PHP 8.4.29, with Redis 8.12.2, with TLS, and Valkey 9.2.2 built from
  their tags with the commits checked: `spec:check` (8 passed, no warning),
  `perf:audit` (0 findings in 159 files), each instruction lane run once
  with its total checked, the 37 examples (36 run, 1 illustrative), the
  catalog check, then `composer check`: style, PHPStan, Psalm, complexity,
  the three suites (1,639 tests, 53,633 assertions, none skipped) and
  mutation testing (3,347 mutants: 3,141 killed, 155 errored and 28 timed
  out, 23 escaped; covered-code MSI 99.31 %, mutation code coverage 100 %),
  then `composer security` and the SBOM;
- on PHP 8.5.14, the unit and conformance suites with the lowest
  dependencies the constraints allow: 1,397 tests, 3 skipped (the two
  comparisons with the pinned sources, which that job does not fetch, and
  the float test that needs a locale the runner lacks);
- the dependency review: no vulnerable package.

CI does not count the instruction lanes (ADR-028).

## 3. End-to-End Verification

The integration suite ran against Redis 8.12.2, with a TLS port, and
Valkey 9.2.2, the versions the catalog was generated from, built from their
tags with the commit checked (`048c952b`, `c9494773`), on 127.0.0.1 with the
debug command on for local connections. To M1's three classes (157 tests,
QD-V462 §2), M2 adds:

- `StreamTransportTest` (24): TCP, Unix sockets and TLS against the real
  servers: a refused connect, a name that does not resolve, a connect, a
  TLS handshake, a write and a read that time out, a reset, a broken pipe
  and a reply cut short, each in the system's words; Nagle's algorithm off;
  certificates verified, a certificate for another name and an unknown
  authority refused; persistent TCP, TLS and Unix sockets kept per key, a
  persistent TLS socket taken back without a second handshake.
- `ConnectionTest` (7) and `HandshakeTest` (9): a batch answered in order;
  a refused, unresolved or silent server failing with nothing sent; a read
  that outlasts its budget; the socket left to the process that opened it
  after `fork()`; a persistent socket closed at shutdown after a fatal error
  left it in the middle of an exchange; RESP3 and RESP2, an ACL user, the
  client's name and a database the server does not have.
- `ClientTest` (23): commands and a missing key as null; a DSN; the
  caller's deadline; a block time longer than the read budget, and a wait
  without end only when the call allows it; a refused connect retried and
  counted; a read repeated on a new connection while a write whose reply
  was lost is not; the back-off while the server loads its dataset (`DEBUG
  RELOAD`); persistent sockets per database, taken back with `RESET` and the
  handshake, and never a reply a reused socket still held; every key under
  its prefix.
- The typed families (16): `StringCommandsTest`, `KeyCommandsTest`,
  `HashCommandsTest`, `HashFieldExpiryTest`, `ListCommandsTest`,
  `SetCommandsTest`, `SortedSetCommandsTest` and `ServerCommandsTest`, each
  against both servers, read the same values in RESP3 and RESP2.
- `BatchesTest` (6): pipelines keep each reply, refusals included, at its
  position; transactions commit, abort when a watched key changes, and are
  discarded when the server refuses a queued command; scripts run by digest
  once the server has learned them.

## 4. Environment

PHP 8.4.28 (CLI; PCOV 1.0.13-dev for coverage, OPcache for the lanes),
Valgrind 3.22.0, Linux x86-64; kcode 1.9.1 (SHA-256 `af1dbe38…`), with the
toolchain of `devkit.lock`: PHPUnit 11.5.56, PHPStan 2.3.7, Psalm 6.19.1,
PHP-CS-Fixer 3.95.27, Infection 0.35.10.

## 5. Mutation and equivalent mutants

Infection 0.35.10 over all of `src`, with the unit and integration suites
against Redis 8.12.2 and Valkey 9.2.2, on `a35671d`, in 6 minutes 10
seconds on two threads: 3,347 mutants; 3,142 killed, 149 errored and 32
timed out, all detected; 24 escaped; none uncovered. MSI and covered-code
MSI are 99.28 %. A run over the five files `a35671d` changed or brought
under test (`KeyExtractor`, `StringMethods`, `ServerInfo`, `BlockTime`,
`ReplyShape`) generated 400 mutants: 383 killed and 17 errored, none
escaped. Two mutants of `ReplyShape::execReplies()` had escaped once a test
named the class (a reply count other than the commands queued, and
`array_values()` of a reply with other keys); the cases added for them kill
both.

Each escaped mutant leaves every observable result unchanged:

| Mutants | Where | Why no test can tell |
|---|---|---|
| 1 | `CommandCatalog::keySpec()`, `$find[1]` read as `$find[0]` for `keynum` | `(int) 'keynum'` is 0, and every `keynum` specification of both pinned sources has a key-count index of 0 (M1) |
| 3 | `OpenAggregate::streamed()` and `add()`: the count of a streamed aggregate, and the early `return false` | a streamed aggregate never completes by count; its count is never 0 after a decrement (M1) |
| 10 | `Parser::compact()` and its two calls | compaction only bounds the buffer's memory: offsets, frames and errors are the same with or without it, at any threshold (M1) |
| 4 | `KeyNumKeys::bounds()`, the bound `count - 1 - start` and `keyCount - 1` | the server's overflow guard; `KeyBounds::fits()` checks the same bound again, so moving it by one changes nothing (M1) |
| 1 | `KeywordSearch::start()`, `startFrom > 0` as `>= 0` | no specification starts at 0, and a search from 0 finds nothing in either direction (M1) |
| 2 | `Client::retrying()`, `usleep($delay * 1_000)` with 999 or 1001 | the back-off waits the policy's delay; a thousandth of it moves no deadline, attempt or result a test can see |
| 1 | `TlsOptions`, `$enabled` negated in the `ext-openssl` check | the suites run with `ext-openssl`, so both conditions are false; this is the line coverage misses (§1.3) |
| 1 | `HashMethods::fieldsBlock()`, `array_values()` removed | `Command::of()` takes the values of its variadic in order, keys and names aside, so the words are the same |
| 1 | `StreamTransport::open()`, the `fclose()` after a failed TLS negotiation removed | the method returns the failure and drops the last reference to the stream, which PHP then closes |

## 6. Findings

Comparing M2 with the command schemas of both sources, the PHP manual and
the running servers found these differences. The code follows the servers,
and a test holds each:

1. `HSETNX`: both schemas give 0 for a field set and 1 for one that
   existed; both servers answer the reverse, 1 when they set the field.
   `hsetNx()` returns true when the field was set.
2. The per-field expiry commands on a missing key: Redis's schema of
   `HEXPIRE` documents an empty array; Redis 8.12.2 and Valkey 9.2.2 both
   send -2 for each field, as Valkey's schema says. `ReplyShape` reads
   either as missing for each field.
3. Two conditions at once: Valkey 9.2.2's `HEXPIRE` takes `XX GT`, Redis
   8.12.2's refuses any two (`Multiple condition flags specified`), and
   `EXPIRE` takes `XX GT` on both. `ExpireCondition` sends one condition,
   which both servers take for every command that has it.
4. `LMOVE` from a missing list: Redis's schema documents only the element;
   both servers send null, as Valkey's schema says. `lmove()` returns null.
5. PHP turns only a canonical decimal integer into an integer array key,
   so `"007"` stays a string and `"7"` becomes 7 (PHP manual, Arrays).
   ADR-004 had it the other way round; it and `Reply\Map` now say so, and
   `HashFields` keeps every field name as the string the server sent.

One finding concerns the toolchain:

6. Devkit 1.9.1 counts the first lane while OPcache still keeps its
   freshly written probe out of the cache, as `opcache.file_update_protection`
   does for 2 seconds (PHP manual, OPcache runtime configuration), so that
   lane moved by 1.9 % between runs. The lanes run with the option at 0
   (ADR-028); the counter could set it itself.

## 7. Open items

- G2: the content criteria of the documentation, beyond the examples that
  run (§17.3).
- G3: a second reviewer.
- The release gate of §24 (G6), before 1.0.0 (M8): Psalm's taint analysis,
  Semgrep with Devkit's rules and Gitleaks through `kcode security:scan`,
  and a `fail-closed` group of tests; `composer security` covers the
  dependency audit and the secret scan today.
- The instruction lanes are counted locally; CI runs each lane once and
  checks its total (ADR-028).
