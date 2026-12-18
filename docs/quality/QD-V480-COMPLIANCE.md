# QD-V480-COMPLIANCE: kariricode/redis, milestone M3

- **Status: PASS** (automated gates)
- **Date:** 2026-12-18
- **Component:** kariricode/redis, unreleased: milestone M3 of SPEC-001 §18
  (Sentinel: the router seam, the Sentinel router, the Sentinel DSN and the
  idle look of §6.6), on top of M2 (connections, the handshake, deadlines,
  the standalone client, typed core commands, pipelines, transactions and
  scripts); kariricode/contract ^2.16 (2.16.0 locked),
  kariricode/exception ^2.1.11 (2.1.11 locked)
- **Revision measured:** `7f4466f` (pull request #6)
- **Standards:** KaririCode Specification 4.8.1 §29 (gates) and §32 (supply
  chain); ARFA 1.3 level 1; OWASP ASVS 5.0 level 2
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Every automated gate of §29.1 passes locally on `7f4466f` and in CI (§1,
§2). PASS covers the automated gates; the content criteria of G2, the
second review of G3 and the release gate of §24 are open (§7). No score is
assigned. Milestone M2's record is this file at `d5d7ed7`; milestone M1's
is [QD-V462](QD-V462-COMPLIANCE.md).

## 1. Gates (Specification 4.8.1 §29.1)

Measured locally on 2026-12-18 with Devkit 1.9.2 (§4).

| Gate | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max on `src`, `tests` and `tools/quality`, strict and PHPUnit rules, cognitive complexity ≤ 15, no baseline | 0 errors | pass |
| Code style | `composer cs-check` | `@PER-CS3x0`, 0 files to fix | 0 of 237 files | pass |
| Complexity | `composer complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 per method; cognitive ≤ 15 (§13.1) | 938 methods within the budgets of Specification 4.8.1; no accepted breach (empty baseline); 19 soft warnings (§1.1) | pass |
| Algorithmic cost | `composer perf-audit` | no finding of §13.3 outside the audit baseline, no stale entry | 0 findings in 166 files, no audit baseline | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1 % of its baseline (§13.4) | 8 lanes passed; `pipeline` +0.51 % with OPcache and −0.60 % with the JIT, the others equal to their baselines (§1.2) | pass |
| Tests | `composer test` | every suite passes; no failure, error, warning, notice, deprecation or risky test | 1,725 tests, 55,564 assertions: unit 1,429, integration 256 (§3), conformance 40; none skipped | pass |
| Coverage | `kcode test --coverage` (PCOV), unit and integration suites | `Core` ≥ 90 %, the rest ≥ 80 % (§19.5) | `src` 99.96 % of lines (2,488 of 2,489), `Core` 100 % (1,540 lines), 776 of 777 methods (§1.3) | pass |
| Mutation | `composer mutation` | MSI ≥ 80 and covered-code MSI ≥ 80 (§19.4) | 3,610 mutants: 3,396 killed, 149 errored and 34 timed out (detected), 31 escaped, each equivalent (§5); MSI 99.14 %, covered-code MSI 99.14 %, mutation code coverage 100 % | pass |
| Conformance | `composer test-conformance` | all pass (§29.2) | 40 tests: `ArfaConformanceTest` 32, `CodeBlockRegistryTest` 3, `CatalogProvenanceTest` 3, `ScenarioTraceabilityTest` 2, which now holds S10, S11 and S12 too | pass |
| Type coverage | `composer psalm` | `errorLevel` 1 on `src`, no baseline | 0 errors; types inferred for 99.88 % of the code; the two handlers of M1 in `psalm.xml`; no `@psalm-suppress` in `src` | pass |
| Security | `composer security` | valid manifest and lock, no advisory, no secret | manifest and lock valid; no advisory in `composer.lock` or `.kcode/composer.lock`; `kcode secret:scan` 0 findings, self-test ok | pass |

`kcode spec:check` passes its 8 checks with no warning against the 4.8.1
manifest Devkit 1.9.2 bundles. `kcode docs:lint` finds 0 issues in 36
documents, and `kcode docs:examples:run` passes the 39 examples of the
README and the docblocks of `src` that run (two more are illustrative: the
README's client and Sentinel examples need servers). `composer sbom` writes
116 components (2 runtime, 114 of the toolchain) and 217 dependency edges.

### 1.1 Soft budgets

`kcode complexity` warns about 19 types with more than 10 public methods,
the soft budget of §13.1. Each count is the protocol's:

| Types | Public methods | Why |
|---|---|---|
| the seven command contracts and the seven traits that implement them | `StringCommands` 17, `KeyCommands` 20, `HashCommands` 28, `ListCommands` 23, `SetCommands` 19, `SortedSetCommands` 26, `ServerCommands` 14, the same for each trait | one method per Redis command of the family (ADR-026) |
| `ReplyShape` | 30 | one reader per shape a typed command documents; M3 adds the address a Sentinel names |
| `ArgumentRefusedException`, `InvalidOptionException`, `MalformedFrameException` | 17, 17, 15 | one named constructor per rule (ADR-027); M3 adds the service name, the Sentinels and the endpoint a connection takes |
| `Connection` | 13 | the lifecycle of SPEC-001 §6.1 (open, exchange, close and their states) and, new in M3, what a router asks of it: `checkingRole()`, `tidy()` and `node()` |

### 1.2 Instruction lanes

`composer perf-cachegrind` on PHP 8.4.28 with OPcache loaded, Valgrind
3.22.0, against `tools/quality/devkit-instructions.json`, measured on the
same build (ADR-028). Each count is the instructions of one steady pass,
after one warm-up pass; the cycle collector did not run.

| Lane | One pass | `opcache` | `jit` | Result |
|---|---|---:|---:|---|
| `parser` | a list of 1,000 strings, a map of 100 fields, 100 doubles, 100 integers and a list of 100 pairs, in reads of 8 KiB | 14,496,769 | 11,526,990 | passed, +0.00 % and −0.00 % |
| `encoder` | 1,000 commands built and encoded as one write | 20,209,710 | 16,252,254 | passed, +0.00 % |
| `hash-slot` | the slots of 10,000 keys, half with a hash tag | 55,882,946 | 21,343,964 | passed, +0.00 % |
| `pipeline` | `Client::pipeline()` with 1,000 commands and a recorded transport | 42,249,707 | 34,981,729 | passed, +0.51 % and −0.60 % |

The `pipeline` lane now asks the router for its connection, looks at the
idle socket once, and hands the connection that read the replies to each
result: 214,142 more instructions with OPcache, within the 1 % budget, so
the baseline stays. The evidence of `kcode perf:cachegrind --json`
(performance-evidence-1.0, revision `7f4466f`) ends `passed`, with the
SHA-256 `0a244e1a1e7381e2839a923751ce61158ba11950116073363c03b697bf3dc07c`.

### 1.3 Coverage

PCOV 1.0.13-dev over the unit and integration suites (1,685 tests), each
line counted for the classes its test names with `#[CoversClass]`. The one
line not run is still the refusal in `TlsOptions` of TLS without
`ext-openssl`, which no suite reaches while PHP has the extension. The
router's own pause, which every other test replaces with one that counts,
runs in one unit test of S12 that waits the real 250 ms.

## 2. CI

CI ran the same gates on GitHub's runners, [run 40](https://github.com/KaririCode-PHP/redis/actions/runs/50378850078)
on `7f4466f`, with kcode 1.9.2 checked against its SHA-256:

- on PHP 8.4.29, with Redis 8.12.2, with TLS, and Valkey 9.2.2 built from
  their tags with the commits checked, and a Sentinel group of each started
  by `tools/sentinel/group.sh` (a primary, a replica and three Sentinels):
  `spec:check` (8 passed, no warning), `perf:audit` (0 findings in 166
  files), each instruction lane run once with its total checked, the 41
  examples (39 run, 2 illustrative), the catalog check, then `composer
  check`: style, PHPStan, Psalm, complexity, the three suites (1,725 tests,
  55,558 assertions, none skipped, the two forced failovers included) and
  mutation testing (3,610 mutants: 3,396 killed, 153 errored and 30 timed
  out, 31 escaped, the same as locally; covered-code MSI 99.14 %, mutation
  code coverage 100 %), then `composer security` and the SBOM;
- on PHP 8.5.14, the unit and conformance suites with the lowest
  dependencies the constraints allow: 1,469 tests, 3 skipped (the two
  comparisons with the pinned sources, which that job does not fetch, and
  the float test that needs a locale the runner lacks);
- the dependency review: no vulnerable package.

The run on `aaf40bc` stopped before the build: the runner could not reach
github.com to clone Redis (`Couldn't connect to server`); the next run, on
`7f4466f`, passed. CI does not count the instruction lanes (ADR-028).

## 3. End-to-End Verification

The integration suite ran against Redis 8.12.2, with a TLS port, and
Valkey 9.2.2, built from their tags with the commit checked (`048c952b`,
`c9494773`), and against a Sentinel group of each: Redis's primary 6381,
replica 6382 and Sentinels 26381 to 26383 (`redis-group`), Valkey's 6383,
6384 and 26389 to 26391 (`valkey-group`), with nodes declared down after 1
s. To M2's suite (242 tests), M3 adds:

- `SentinelTest` (11): each family's primary found through its Sentinels,
  the database included; a first Sentinel that is down (S11); a service no
  Sentinel knows (RD_4731); no Sentinel listening (RD_4730, with the
  system's words); a connection the primary killed, found again on the next
  call; and S10, in the group `failover`: `SENTINEL FAILOVER` on each group,
  then, once the Sentinels name the replica and the old primary has become
  a replica, the same client writes to the new primary. Each forced
  failover took about 11 s, 8 of them Sentinel's wait before it demotes an
  old primary that stays up; four runs in a row passed.
- `StreamTransportTest` (+3): an idle socket the peer closed reads as
  closed, and one with bytes waiting does not, which stay unread; the same
  over TLS, where the server's closing alert comes first; the look never
  waits and leaves the socket waiting for replies as before.
- `ClientTest`: a connection the server killed while idle (S02) is replaced
  before the next command is sent, so a write runs once on the new one.

## 4. Environment

PHP 8.4.28 (CLI; PCOV 1.0.13-dev for coverage, OPcache for the lanes),
Valgrind 3.22.0, Linux x86-64; kcode 1.9.2 (SHA-256 `cee83f3c…`), with the
toolchain of `devkit.lock`: PHPUnit 11.5.56, PHPStan 2.3.7, Psalm 6.19.1,
PHP-CS-Fixer 3.95.27, Infection 0.35.10.

## 5. Mutation and equivalent mutants

Infection 0.35.10 over all of `src`, with the unit and integration suites
against Redis 8.12.2, Valkey 9.2.2 and their Sentinel groups, the group
`failover` left out (`infection.json5`), on the sources of `7f4466f`, in 10
minutes 13 seconds on two threads: 3,610 mutants; 3,396 killed, 149
errored and 34 timed out, all detected; 31 escaped; none uncovered. MSI and
covered-code MSI are 99.14 %. A first run over the files M3 changed
(1,289 mutants) left 18 escaped: the tests then added kill a `ROLE` reply
read by an index past its first element, a socket left non-blocking after
the look, a look that waits a second, and a `null` before a silent last
Sentinel read as RD_4730; and `SentinelRouter` lost three branches no
input reaches (an address kept beside its connection, and the diagnostics
of a silence that could not be null).

Each escaped mutant leaves every observable result unchanged. The 24 of M1
and M2 are unchanged:

| Mutants | Where | Why no test can tell |
|---|---|---|
| 1 | `CommandCatalog::keySpec()`, `$find[1]` read as `$find[0]` for `keynum` | `(int) 'keynum'` is 0, and every `keynum` specification of both pinned sources has a key-count index of 0 (M1) |
| 3 | `OpenAggregate::streamed()` and `add()`: the count of a streamed aggregate, and the early `return false` | a streamed aggregate never completes by count; its count is never 0 after a decrement (M1) |
| 10 | `Parser::compact()` and its two calls | compaction only bounds the buffer's memory: offsets, frames and errors are the same with or without it, at any threshold (M1) |
| 4 | `KeyNumKeys::bounds()`, the bound `count - 1 - start` and `keyCount - 1` | the server's overflow guard; `KeyBounds::fits()` checks the same bound again, so moving it by one changes nothing (M1) |
| 1 | `KeywordSearch::start()`, `startFrom > 0` as `>= 0` | no specification starts at 0, and a search from 0 finds nothing in either direction (M1) |
| 2 | `Client::retrying()`, `usleep($delay * 1_000)` with 999 or 1001 | the back-off waits the policy's delay; a thousandth of it moves no deadline, attempt or result a test can see (M2) |
| 1 | `TlsOptions`, `$enabled` negated in the `ext-openssl` check | the suites run with `ext-openssl`, so both conditions are false; this is the line coverage misses (§1.3) |
| 1 | `HashMethods::fieldsBlock()`, `array_values()` removed | `Command::of()` takes the values of its variadic in order, keys and names aside, so the words are the same (M2) |
| 1 | `StreamTransport::open()`, the `fclose()` after a failed TLS negotiation removed | the method returns the failure and drops the last reference to the stream, which PHP then closes (M2) |

M3 adds seven:

| Mutants | Where | Why no test can tell |
|---|---|---|
| 2 | `SentinelRouter`'s own pause, `usleep($milliseconds * 1_000)` with 999 or 1001 | a thousandth of 250 ms moves nothing a test can see, as for the back-off |
| 1 | `SentinelRouter::waitForTheFailover()`, `$remaining <= 250` as `< 250` | the two differ only when exactly 250 ms remain, an instant no test can hold the clock at |
| 1 | `StreamTransport::isClosedByPeer()`, the select's 0 µs as 1 µs | one microsecond of waiting |
| 1 | `StreamTransport::isClosedByPeer()`, the `return false` of a socket that does not read as ready removed | `feof()` then looks itself, without waiting either (PHP checks a socket's liveness with a zero timeout), and finds it open: the select only spares its two `fcntl` calls and the peek |
| 2 | `StreamTransport::isClosedByPeer()`, `stream_set_blocking($socket, false)` removed or given `true` | on a ready socket the two differ only for a TLS record whose rest has not arrived, which a blocking peek would wait for; no test peer can split a record the server's TLS writes |

## 6. Findings

Comparing M3 with the Sentinel client specification, the command schemas
of both sources, their `sentinel.c` and the running groups found these
facts. The code follows the servers, and a test holds each:

1. `SENTINEL GET-MASTER-ADDR-BY-NAME` for a service a Sentinel does not
   monitor: Redis's schema documents only the two-element array; Valkey's
   adds `null` ("No primary with the given name is monitored"). Both
   running Sentinels answer null, `_` in RESP3 and `*-1` in RESP2, which
   `ReplyShape::primaryAddress()` reads as unknown.
2. A Sentinel takes `HELLO 3` (`mode` `sentinel`), the credentials in it
   and `CLIENT SETINFO`, so the handshake is the node's; it refuses `RESET`
   (`ERR unknown command 'RESET'`) and has no databases. A connection to a
   Sentinel is therefore never persistent, whose handshake starts with
   `RESET`, and uses database 0.
3. Redis 8.12.2 accepts any master name without control characters
   (`sentinelStringContainsControlChars()` in `SENTINEL MONITOR`), spaces
   included; `SentinelService` takes the same names, percent-encoded in a
   DSN.
4. When a Sentinel turns a node into a replica, it sends, in one
   transaction, `REPLICAOF`, `CONFIG REWRITE` and `CLIENT KILL TYPE normal`
   and `pubsub` (`sentinelSendSlaveOf()`): an idle client of a demoted
   primary finds its socket closed. SPEC-001 §6.6 now replaces such a
   socket before sending, and the router asks the Sentinels again.
5. An old primary that stays up is demoted only `sentinel_publish_period *
   4`, 8 s, after it last reported its role (`sentinel.c`, the
   reconfiguration of a slave that reports itself master); until then it
   takes writes. Every forced failover of the suite took about 11 s; the
   window is a limit of SPEC-001 §19.
6. PHP's `feof()` on a TLS stream peeks at the next record (OpenSSL's
   `SSL_peek()` in the stream's liveness check), so the server's closing
   alert reads as the end, while a plain `recv(MSG_PEEK)` sees the alert's
   bytes as data. Measured on the TLS port: on an idle socket killed with
   `CLIENT KILL`, the peek read one byte, `0x17`, the type of the TLS 1.3
   record that carries the alert, and `feof()` read the end; a reply
   waiting to be read reads as open with both.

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
- Deferred by M3 (SPEC-001 §18, §19): replicas and read preference (M4), the
  `+switch-master` listener (M5), the ping of a half-open connection and a
  failover that kills a node (M8).
