# SPEC-001: KaririCode Redis — Client Specification

This specification defines what `kariricode/redis` does: its layers, its
protocol handling, how it finds keys and routes commands, how connections
live and die, what each failure raises, how it is configured, and which
scenarios it must survive. The decisions behind it are the ADRs in
`docs/adr/`; this document states the resulting behaviour precisely enough
to implement and test it.

| | |
| --- | --- |
| Package | `kariricode/redis`, namespace `KaririCode\Redis` |
| Status | Design baseline; no release yet (§18) |
| Conformance | KaririCode Specification 4.11.1, ARFA 1.3 level 1, OWASP ASVS 5.0 level 2 |
| Error block | `RD` 4600–4799, claimed in kariricode/exception `CODE-BLOCKS.md` (2.1.11); 4500–4699 before kariricode/rest-api claimed 4500–4599 (ADR-007) |
| PHP | 8.4 and 8.5 |
| Servers | Redis 6.2, 7.2, 7.4, newest two 8.x; Valkey 7.2, 8.1, newest 9.x (ADR-025) |

## Contents

1. [Scope: the needs this client answers](#1-scope-the-needs-this-client-answers)
2. [Sources of truth](#2-sources-of-truth)
3. [Architecture](#3-architecture)
4. [Protocol](#4-protocol)
5. [Command catalog, keys and slots](#5-command-catalog-keys-and-slots)
6. [Connections](#6-connections)
7. [Topologies](#7-topologies)
8. [Execution](#8-execution)
9. [Errors](#9-errors)
10. [Configuration](#10-configuration)
11. [Security](#11-security)
12. [Observability](#12-observability)
13. [Higher-level modules](#13-higher-level-modules)
14. [Ecosystem interface points](#14-ecosystem-interface-points)
15. [Scenario catalog](#15-scenario-catalog)
16. [Verification](#16-verification)
17. [Compatibility](#17-compatibility)
18. [Milestones](#18-milestones)
19. [Limits](#19-limits)

## 1. Scope: the needs this client answers

Three studies preceded this design: an architecture review of seven PHP
clients (Predis, phpredis, Relay, Valkey GLIDE for PHP, amphp/redis,
clue/reactphp-redis, Credis); a survey of Redis 8.x and Valkey 9.x features
the clients do not use (opportunities O1–O11); and a survey of community
complaints in issue trackers, framework trackers and forums, counted on
2026-12-16 (needs N1–N8). This table is the traceability matrix: every row
is answered by the decisions named, and verified by the scenarios of §15.

| Need or opportunity | Evidence | Decisions | Scenarios |
| --- | --- | --- | --- |
| N1 errors that name their cause | phpredis #70 (138 comments), #1543 (41, open); predis #32, #33, #507; WordPress forum | ADR-007, ADR-009 | S01–S05 |
| N2 failover that recovers in long-running processes | predis #1693, #1648, #1713; phpredis #2620, #2351, #2202; Laracasts (`READONLY` after an ElastiCache failover) | ADR-010, ADR-012 | S10–S17 |
| N3 a version contract and a codec without injection | phpredis #2562, #2383, #2385; predis #1534, #1539, #1553, #1618; CVE-2026-84372 | ADR-005, ADR-025 | S06, S07, S33 |
| N4 session locking that does not serialize readers | phpredis #1862 (30 votes), #37, #1422, #2382, #2664; magento2 #34758, PR #38729; Adobe knowledge base | ADR-019, ADR-020 | S29, S30 |
| N5 fork and multi-process safety | phpredis #474 (45 comments), #2491 | ADR-008 | S08 |
| N6 managed-service profiles | phpredis #2724, #2503; predis #480, #1655; Laravel 13.5.0, PR #57651 | ADR-013, ADR-022 | S18–S20 |
| N7 a client-neutral format | `false` versus `null` in Laravel; phpredis #1477; Credis #84; GLIDE #342 | ADR-014, ADR-015 | S31, S32 |
| N8 installation without pain | phpredis #2345, #2688; Relay #128, #155, #30; GLIDE #217, #152 | ADR-002 | — (no native code) |
| O1 client-side caching | phpredis #2436; Relay license limits | ADR-017 | S26, S27 |
| O2 routing from server metadata | predis #1095; drupal.org 2900947; WordPress (`PING` over clusters) | ADR-006, ADR-011 | S21, S22 |
| O3 RESP3, pushes, async | clue/reactphp-redis #98; phpredis #2689; predis #1791 | ADR-004, ADR-018 | S23–S25 |
| O4 `RESET` and connection discard | phpredis #1222, #1920, #2536; predis #1629 | ADR-008 | S06, S09 |
| O5 replicas and availability zones | phpredis #2503, #2724; drupal.org 3317492 | ADR-013 | S18, S19 |
| O6 compare-and-set without Lua | no direct request; lock release in N4 | ADR-019 | S29 |
| O7 streams as a reliable queue | Symfony Messenger keepalive (7.3) and cluster (8.1) | ADR-021 | S28 |
| O8 fan-out and pipelines in cluster | phpredis #1910 (18 votes); Laravel Horizon; PR #57651 | ADR-011 | S21, S22 |
| O9 short-lived credentials | Entra ID libraries without PHP; predis #1534, #1543 | ADR-016 | S34 |
| O10 telemetry from inside the client | predis #1618 closed for lack of data | ADR-023 | every scenario emits its events |
| O11 vector sets and new commands | no typed support in PHP clients | ADR-026 | S36 |

**Non-goals for 1.0:** a shared cross-worker cache (ADR-017), Redlock across
independent primaries (ADR-019), an ORM or object mapper, transparent
serialization (ADR-015), the `MONITOR` command, Redis Enterprise proprietary
APIs, and smart client handoffs until their wire format is published
(ADR-022).

## 2. Sources of truth

Normative order (ADR-001): the protocol specification, the official
reference documentation, the official server source at a pinned tag, the
server at run time, and only then other clients as prior art.

| Source | Revision read | Used for |
| --- | --- | --- |
| `redis/redis-specifications` | `protocol/RESP2.md`, `protocol/RESP3.md`, `uri/redis.txt`, `uri/rediss.txt` | §4, §10 |
| `redis/docs` (redis.io) | commit `faaf253` | key specs, command tips, cluster spec, Sentinel clients, client-side caching, connection URLs, error handling, error messages, smart client handoffs, client-side failover |
| `redis/redis` | tag 8.12.2, commit `048c952` | `src/commands/*.json` (480 commands and subcommands) |
| `valkey-io/valkey` | tag 9.2.2, commit `c949477` | `src/commands/*.json` (451 commands and subcommands) |

The catalog generator (§5.2) records the SHA-256 of every file it reads.
Recorded disagreements between documentation and source:

| Topic | Documentation | Source | Followed |
| --- | --- | --- | --- |
| Commands with incomplete or unknown key specifications | "only `SORT` and `MIGRATE`" (key specs page) | Redis 8.12.2 also marks `XREAD`, `XREADGROUP`, `GEORADIUS` and `GEORADIUSBYMEMBER` incomplete; Valkey 9.2.2 gives `EXEC` (conditional, 9.2) unknown specifications | source |
| Field name for the key step | `keystep` (key specs page, `COMMAND` reply) | `step` in the JSON files | each in its own context |

## 3. Architecture

### 3.1 Layers

```text
┌──────────────────────────────────────────────────────────────────────┐
│ Client: typed commands, execute(), pipeline(), transaction(),        │
│ scripts, Subscriber, ClientSideCache, Lock, StreamConsumer,          │
│ RedisSessionHandler                                                   │
├──────────────────────────────────────────────────────────────────────┤
│ Routing: Router (Standalone | Sentinel | Cluster | MultiEndpoint),   │
│ redirect, retry and policy decisions (pure)                           │
├──────────────────────────────────────────────────────────────────────┤
│ Connection: handshake plan, state machine, deadlines, reuse, PID     │
│ guard; Transport port (StreamTransport, RecordedTransport)            │
├──────────────────────────────────────────────────────────────────────┤
│ Catalog: generated command specs, key extraction, hash slots,        │
│ policies, capabilities (pure)                                         │
├──────────────────────────────────────────────────────────────────────┤
│ Protocol: Encoder, Parser, reply model (pure)                         │
└──────────────────────────────────────────────────────────────────────┘
```

Each layer depends only on those below it; only a `Transport`
implementation performs I/O (ADR-003).

### 3.2 Namespaces

Following Spec §31's project structure and the ecosystem's `Enum` folder;
the milestone of §18 that brings each part is in brackets:

| Namespace | Holds |
| --- | --- |
| `KaririCode\Redis` | `Client` [M2] |
| `…\Contract` | key search ports `BeginSearch`, `FindKeys` [M1]; `Transport`, `CredentialsProvider`, `Codec`, `PushListener`, `AttributeListener`, typed command interfaces (`StringCommands`, `KeyCommands`, `HashCommands`, `ListCommands`, `SetCommands`, `SortedSetCommands`, `ServerCommands`, ...) [M2–M7] |
| `…\Enum` | `ServerFamily`, `CommandFlag`, `KeyFlag`, `RequestPolicy`, `ResponsePolicy`, `FrameKind`, `ParseSignal` [M1]; `Protocol`, `ConnectionState`, `ConnectionEvent`, `Phase`, `Execution`, `IoFault`, `Idempotent`, `Overwrite`, `Distinct`, `ExpiryOutcome`, `PersistOutcome`, `ListEnd`, `Placement`, `Order`, `ScoreEnd`, `Flush` [M2]; `ReadPreference` [M4] |
| `…\ValueObject` | `Command`, `Key`, `Frame`, `CommandSpec`, `KeySpec`, the key searches and spans, `KeyPositions`, `Reply\*` [M1]; `Endpoint`, `Credentials`, `Deadline`, `Diagnostics`, `IoFailure`, `ServerInfo`, results such as `Expiration`, `HashFields`, `ListPop`, `ScoredMember`, `SortedSetPop`, `PipelineResult` and `TransactionResult` [M2–M6] |
| `…\Configuration` | `ParserLimits` [M1]; `ClientConfig`, `Dsn`, `Timeouts`, `TlsOptions` [M2]; `SentinelService` [M3]; `Profile` [M7] |
| `…\Core\Protocol` | `Encoder`, `Parser` and its `OpenAggregate` [M1] |
| `…\Core\Catalog` | `CommandCatalog`, `KeyExtractor`, `NativeKeyExtractor`, `HashSlot`, `Generated\CommandTable` [M1]; `Capability` [M2] |
| `…\Core\Connection` | `Connection`, `Attempt`, `Handshake`, `Lifecycle`, `ShutdownGuard`, `StreamTransport`, `RecordedTransport` [M2] |
| `…\Core\Routing` | `Router`, internal, since it hands out connections; `StandaloneRouter`, `SentinelRouter` [M3]; `ClusterRouter`, `SlotMap`, decisions [M4] |
| `…\Core\Execution` | `Script`, `DefaultRetryPolicy`, `KeyPrefix` [M2]; pipelines and transactions run in `Client`, their results are `ValueObject\PipelineResult` and `ValueObject\TransactionResult` [M2] |
| `…\Command` | options value objects (`Expiry`, `SetCondition`, `ExpireCondition`, `FieldCondition`, `ListMove`, `Block`, `ScoreCondition`, `ScoreRange`, `Limit`, ...) [M2]; the `Generated\*` builders of ADR-026 [after 1.0] |
| `…\Core\Command` | `ReplyShape`, the reader of each typed method's one shape, and one trait per family of typed methods that `Client` uses (`StringMethods`, `KeyMethods`, `HashMethods`, `ListMethods`, `SetMethods`, `SortedSetMethods`, `ServerMethods`, ...) [M2] |
| `…\Exception` | `RedisCode`, `RedisException`, `ExchangeFailure` (the failures that carry `Diagnostics`), and one final class per failure, whose named constructors state the rule, in the family of whoever must act (§9, ADR-027, kariricode/exception SPEC-001 §4) [M1 and on] |
| `…\Event` | PSR-14 events (§12) [M7] |
| `…\Integration` | codec adapters [M2]; `RedisSessionHandler` [M6] |
| `…\Provider` | `RedisServiceProvider` [M8] |

### 3.3 Dependencies

Runtime: `php ^8.4`, `kariricode/contract`, `kariricode/exception`,
`psr/event-dispatcher` and `psr/log` (interfaces only). Suggested:
`ext-openssl` (TLS), `kariricode/serializer` (codecs),
`kariricode/circuit-breaker` (multi-endpoint failover), `ext-igbinary`,
`ext-msgpack`, `ext-zstd`, `ext-lz4`, `ext-lzf` (codecs for data written by
phpredis). No `require-dev` for tools (ADR-025).

## 4. Protocol

### 4.1 Encoding

- A command is a RESP array of bulk strings: `*<n>\r\n` then
  `$<len>\r\n<bytes>\r\n` per argument; inline commands are never sent.
- `string` arguments are sent as bytes; `int` in decimal; `float` in the
  shortest decimal that round-trips, a whole number below 10^15 in plain
  digits (`100`, not `1.0e+2`), `inf` and `-inf` for infinities; `NAN`
  is refused (RD_4760); `bool` and `null` are refused, so a caller never sends
  `"1"` or `""` by accident.
- A pipeline is the concatenation of its commands' frames, written with as
  few `fwrite()` calls as the transport allows.

### 4.2 Parsing

The parser is a state machine over one buffer (ADR-005):
`feed(string): void`, `next(): ?Frame`. It accepts every RESP2 and RESP3
type, including streamed strings (`$?` with `;` chunks) and streamed
aggregates (`*?`, `%?`, `~?` terminated by `.`), and validates:

| Rule | Error |
| --- | --- |
| first byte is one of `+ - : $ * _ , # ! = ( % ~ \| >` | RD_4650 |
| lengths are decimal, `-1` only for RESP2 nulls, no leading `+` | RD_4650 |
| every line ends in CRLF; every bulk payload is followed by CRLF | RD_4650 |
| doubles: digits with optional fraction and exponent, `inf`, `-inf`, `nan`; also `-nan`, `NAN` and `nan(...)` from servers before 7.2 | RD_4650 |
| booleans: `#t` or `#f` | RD_4650 |
| verbatim strings: a three-byte format and `:` before the text | RD_4650 |
| map entries: an even number of elements | RD_4650 |
| a header announcing more than a limit (§4.3) | RD_4651 |

### 4.3 Limits

| Limit | Default | Option |
| --- | --- | --- |
| bulk string, verbatim string, blob error length | 512 MB | `limits.bulk_bytes` |
| simple string, simple error, number, double, big number line | 64 KB | `limits.line_bytes` |
| aggregate length (array, set, push; map pairs × 2) | 16,777,216 | `limits.aggregate_elements` |
| nesting depth | 64 | `limits.depth` |

### 4.4 Reply model

| RESP | PHP value |
| --- | --- |
| null, RESP2 null bulk and null array | `null` |
| number | `int` |
| double | `float` (`INF`, `-INF`, `NAN`) |
| boolean | `bool` |
| blob string, simple string | `string` |
| big number | `Reply\BigNumber` |
| verbatim string | `Reply\VerbatimString` |
| array, set | `list<mixed>` |
| map | `Reply\Map` (ordered pairs, original key types) |
| error inside an aggregate | `Reply\ErrorReply` |
| error as the whole reply | exception (§9) |
| push | `PushListener` of the connection, never returned |
| attribute | `AttributeListener`, never part of the value |

### 4.5 Handshake

A connection's first round trip is one pipeline (ADR-004, ADR-008), planned
by `Core\Connection\Handshake`:

1. `HELLO 3 [AUTH <user> <secret>] [SETNAME <name>]`, after `RESET` on a
   persistent socket (§6.2);
2. `CLIENT SETINFO LIB-NAME kariricode-redis`, `CLIENT SETINFO LIB-VER
   <version>` (servers from 7.2; errors from older servers are ignored);
3. `SELECT <db>` when the database is not 0;
4. `CLIENT TRACKING ON [OPTIN] [BCAST PREFIX ...] [NOLOOP]` when the
   client-side cache is enabled;
5. `READONLY` on a cluster replica connection.

If `HELLO 3` fails with `NOPROTO` or an unknown-command error, the
connection uses RESP2 in a second round trip: `AUTH`, `CLIENT SETNAME`, then
steps 2, 3 and 5 (the cache needs RESP3); a configuration that requires
RESP3 fails instead with RD_4653, and one that pins RESP2 starts with that
plan and never sends `HELLO`. `AUTH` names the user only when it is not
`default`, the form servers before 6.0 accept. An authentication error in
step 1 is RD_4664 and never a fallback. Any other error reply, except to
`CLIENT SETINFO`, fails the handshake with the exception of its code
(§9.2), phase `Handshake`, and poisons the connection; so does an I/O
failure, and the caller's command, not sent yet, is `NotSent`. `HELLO 3`
answers its map or an error: any other reply means the replies are out of
step with the commands, RD_4652, and the connection is poisoned the same
way.

The `HELLO` reply is kept as `ValueObject\ServerInfo`: the server's name,
which tells Redis from Valkey and so the catalog that names its commands,
its version, the protocol, mode, role, the connection's ID and Valkey's
availability zone. `LIB-VER` is the package's version, with `-dev` while it
is unreleased.

## 5. Command catalog, keys and slots

### 5.1 Data model

`CommandSpec` (immutable): `name` (canonical, upper case, subcommands as
`CLIENT SETINFO`), `arity`, `flags` (set of `CommandFlag`), `aclCategories`,
`keySpecs` (list of `KeySpec`), `requestPolicy`, `responsePolicy`,
`nondeterministic` (output, output order), `availability` (per server family:
first version, or absent), `deprecatedSince`, `replacedBy`.

`KeySpec`: `beginSearch` (`Index(pos)`, `Keyword(keyword, startFrom)`,
`Unknown`), `findKeys` (`Range(lastKey, step, limit)`, `KeyNum(keyNumIndex,
firstKey, step)`, `Unknown`), `access` (`RO`, `RW`, `OW`, `RM`),
`operations` (`access`, `update`, `insert`, `delete`), `notKey`,
`incomplete`, `variableFlags`.

### 5.2 Generation

`tools/catalog/generate.php <redis-checkout> <valkey-checkout>` reads
`src/commands/*.json` of each checkout and writes
`src/Core/Catalog/Generated/CommandTable.php`: the tags, commits and SHA-256
of the sources it read, and one typed constant per fact (arity, flags, key
specifications, tips, first version, group, containers, deprecation), each
keyed by server family. When a command exists in both families with
different metadata, the entry keeps both and the router consults the family
the server reported in `HELLO` (for example Redis's `DELEX` takes an
optional condition with `IFDEQ` and `IFDNE`; Valkey's requires `IFEQ` or
`IFNE`). With `--check`, the generator builds the table in memory and
compares it with the committed file; the conformance suite runs that check
whenever the pinned sources are in `build/sources/`, and CI always does.

### 5.3 Key extraction

For argument list `args` (command name at index 0), each `KeySpec` yields
key positions as `getKeysUsingKeySpecs()` in the server (`src/db.c` of both
pinned sources) computes them:

1. **begin search.** `Index(pos)`: start at `pos`; a `pos` past the last
   argument yields no keys from this spec, as Valkey decides and as Redis
   reaches through `pfmergeGetKeys()` for the one valid call where it happens
   (`PFMERGE destkey`). `Keyword(k, from)`: search for `k`
   (case-insensitive) from `from` forwards, never reading the last argument,
   or from `count(args) + from` backwards, stopping before index 1; start at
   the keyword's index + 1. Not found: no keys from this spec.
2. **find keys.** `Range(last, step, limit)`: if `last >= 0`, the last key is
   at `start + last`; if `last < 0` and `limit` is 0, at `count(args) +
   last`; otherwise at `start + (count(args) - start) / limit + last`, which
   keeps the first `1/limit` of what follows (the streams of `XREAD`). Keys
   are taken every `step`. `KeyNum(idx, first, step)`: the number of keys
   `n` is the argument at `start + idx`, a canonical non-negative decimal;
   keys run from `start + first` to `start + first + (n - 1) × step`.
3. **fit.** A span the arguments cannot hold (past the end, or empty: a key
   count of 0) or a count that is not canonical makes the spec invalid for
   the call. The server then drops every key it found and calls the
   command's own key function, which for every such call of the pinned
   sources returns none (`EVAL script 0`, `ZUNIONSTORE dst 0`); the
   extractor returns none. For calls the server refuses, that function
   sometimes reads the count leniently (`atoi("01")`); the extractor does
   not, and the server refuses the call either way.
4. `Unknown` or `incomplete`: use the native extractor when one exists
   (`XREAD`, `XREADGROUP`, `SORT`, `SORT_RO`, `MIGRATE`, `GEORADIUS`,
   `GEORADIUSBYMEMBER`, Valkey's conditional `EXEC`), mirroring the server's
   `*GetKeys` function word for word, else `COMMAND GETKEYS` on a node of
   the topology. An incomplete specification never yields a wrong key (key
   specs page), so its keys are a safe lower bound for routing; the prefix
   needs the complete set, and without it a prefixed client refuses the
   command (RD_4704) rather than leave a key unprefixed.
5. `notKey` positions count for the slot, not for the prefix, and never
   drop the keys: `COMMAND GETKEYS` skips them.

The integration suite compares the extractor with `COMMAND GETKEYS` of the
pinned servers for every kind of specification and every native extractor
(§17).

### 5.4 Hash slots

`slot(key) = crc16_xmodem(tag(key)) mod 16384`, where `tag(key)` is the
substring between the first `{` and the first `}` after it when that
substring is not empty, else the whole key (cluster specification). Test
vectors: `crc16("123456789") = 0x31C3`; `slot("{user1000}.following") =
slot("{user1000}.followers")`; `slot("foo{}{bar}")` hashes the whole key;
`slot("foo{{bar}}zap")` hashes `{bar`.

### 5.5 Capabilities

`Capabilities` answers from the catalog, the `HELLO` reply and, when needed,
`COMMAND INFO`: `Resp3`, `Reset`, `ClientSetInfo`, `ClusterShards`,
`SetIfEquals`, `SetIfNotEquals`, `SetIfDigest`, `DeleteIfEquals`,
`XAutoClaim`, `XReadGroupClaim`, `XAckDel`, `XAddIdempotent`, `WaitAof`,
`ReadOnlyScripts`, `AvailabilityZone`, `MultiDatabaseCluster`.

## 6. Connections

### 6.1 States

| From | Event | To |
| --- | --- | --- |
| Closed | `Open` | Connecting |
| Connecting | `SocketReady`: the socket, and TLS when enabled, is up | Handshaking |
| Connecting | `ConnectFailed`: refused, unresolved, timeout, TLS failure | Closed (exception) |
| Handshaking | `Sent` and `Replied`: the handshake's commands and replies | Handshaking |
| Handshaking | `HandshakeDone`: every handshake reply read and accepted | Ready |
| Ready | `Sent`: a command, from its first byte | Busy(1) |
| Busy(n) | `Sent` | Busy(n + 1) |
| Busy(n) | `Replied`: a reply read | Busy(n − 1), or Ready when n is 1 |
| Ready | `Reuse`: `RESET` and the handshake again (§6.2) | Handshaking |
| Ready | `Subscribe`: the `SUBSCRIBE` family (RESP2) | Subscribed |
| Subscribed | `Unsubscribe`: the last subscription removed | Ready |
| Handshaking, Ready, Busy(n), Subscribed | `Failed`: timeout, reset, EOF, protocol error, an error reply to the handshake | Poisoned |
| Handshaking, Ready, Busy(n), Subscribed | `ProcessChanged`: the process ID changed | Abandoned (dropped without I/O) |
| any | `Close` | Closed (a poisoned socket is closed and never read again) |

Each command is one `Sent` from its first byte and each reply read one
`Replied`, so the replies due are counted at every step: `Ready` has none,
a reply cannot be read for the wrong command, and a connection that is not
`Ready` or `Closed` between exchanges was broken off in the middle of one
(ADR-008). A reply that is not due, a `HandshakeDone` with replies still
due, and every pair the table does not list throw RD_4628.
`Core\Connection\Lifecycle` holds the state and the replies due, and its
`after()` is the table as a pure function.

### 6.2 Reuse

A persistent or pooled connection is checked out with `RESET` and the
handshake replayed in the same round trip (§4.5). Connections to servers
before 6.2 are closed after each exchange. The reuse key is a hash of host,
port, TLS settings, username, database, protocol and client name.

A persistent socket (`ClientConfig::$persistent`, `persistent=1` in a DSN)
outlives its client: PHP keeps it for the process, and the next client of
the same configuration takes it back. `ClientConfig::reuseKey()` is the
SHA-256 of those fields (the node as `Endpoint::label()` names it), never of
the secret; the connection adds the owner's process ID, so a child of
`fork()` never takes the parent's socket. `StreamTransport` hands the key
to PHP as a path after a TCP address, which the connect ignores, and as the
port of a Unix socket's, which a socket path ignores when it is not
positive (`pfsockopen()`); a socket that comes back secured skips the TLS
handshake.

Every handshake on a persistent socket starts with `RESET`. Its reply must
be `RESET`: any other is a reply of an earlier exchange the socket still
held, so the socket is discarded unread, RD_4652, and the caller's command,
`NotSent`, runs on a new socket (§8.5). A server that answers that it does
not know `RESET` has its socket closed after each exchange.

A socket is kept only idle. A shutdown function closes one that the
process leaves in the middle of an exchange (connecting, shaking hands, or
owing replies), after a fatal error too: `Core\Connection\ShutdownGuard`
holds the connection during each exchange, since a fatal error skips
destructors and frees the objects of the functions it stops before the
shutdown functions run. The connection's next exchange closes one that
something outside it broke off, such as an exception from a listener.
`close()` ends a persistent socket; letting the client go keeps it.

### 6.3 Deadlines

| Budget | Default | Covers |
| --- | --- | --- |
| `connectTimeout` | 1,000 ms | DNS, TCP, TLS |
| `readTimeout` | 2,000 ms | each write and each reply; blocking commands add their own block time to their reply's (ADR-009) |
| `operationDeadline` | 5,000 ms | the whole call: connections, handshake, redirects, retries |

All are monotonic (`hrtime()`); per-call overrides are allowed. A blocking
command with block time 0 requires `Deadline::none()` explicitly.

`ValueObject\Deadline` is an absolute instant: `Deadline::in($ms)` starts
a budget of 0 to 10^12 ms now (RD_4603 outside that range), and its queries
take a reading of `hrtime(true)`, so they are pure. What is left is rounded
up to the whole millisecond, the unit PHP waits on a socket in, so a wait
never ends before its deadline and only a deadline that has passed has
nothing left; `earliest()` picks the one that ends first, which is how a
read budget is capped by the operation's. A failure names the budget that ran out: the
connect or read budget (RD_4622, RD_4624, RD_4625), or the operation's
(RD_4629) when it was the earlier one.

### 6.4 Transport

`Contract\Transport` is the only port that moves bytes (ADR-003): `open()`
within the connect deadline, `send()` and `receive()` within theirs, and
`close()`. It returns a failure as an `IoFailure`, the `IoFault` with the
system's words, instead of throwing, so a recorded script states a failure
as plainly as bytes, and the connection builds the exception with the phase
and the budget only it knows.

- `StreamTransport` is the blocking implementation: TCP with `TCP_NODELAY`,
  Unix sockets, and TLS negotiated on the TCP socket, non-blocking under
  `stream_select()`, so the handshake spends what is left of the connect
  budget and never a second one. A write and a read set the socket's
  timeout to what is left first. PHP's warnings are caught while each step
  runs and become the failure's words; none reaches the application's error
  handler. A connect that fails once the deadline has passed is `TimedOut`,
  one PHP cannot resolve is `Unresolved`, any other is `Refused` (a missing
  socket path included). PHP reports a reset seen while reading as an end
  of file, so a read reports `Closed` for both; a write reports `Reset`.
- `RecordedTransport` replays a script: each read returns the next step,
  bytes or a failure, and an exhausted script times out; opens and a write
  failure after a number of bytes are scripted too.

### 6.5 Exchanges

`Core\Connection\Connection` writes a batch of commands whole and reads one
reply for each, opening the socket first when it is closed; RESP3 pushes
that arrive between replies go to a listener (ADR-018). A failure is the
exception of its fault and of the step it struck:

| Fault | Connecting | Writing | Reading |
| --- | --- | --- | --- |
| `Refused`, `Closed` | RD_4620 | RD_4627 | RD_4626 |
| `Unresolved` | RD_4621 | RD_4627 | RD_4626 |
| `TlsFailed` | RD_4623 | RD_4627 | RD_4626 |
| `Reset` | RD_4620 | RD_4627 | RD_4627 |
| `TimedOut` | RD_4622 | RD_4624 | RD_4625 |
| `TimedOut`, the operation's deadline first | RD_4629 | RD_4629 | RD_4629 |

Each carries `Diagnostics`: the command in flight, by name and subcommand;
the bytes the exchange wrote and read; the time and the limit of the
deadline that applied; the system's words. A connect failure is `NotSent`;
a write failure is `NotSent` while no command of the batch was written
whole, `Unknown` after; a read failure is `Unknown`. After any failure once
connected, and after a reply that breaks the grammar or a limit (whose
exception passes through), the connection is poisoned: its socket is closed,
its unread bytes dropped, and the next exchange opens a new socket. A
process ID other than the one that opened the socket means `fork()`: the
socket is dropped without a byte written or read, and a new transport opens
the next one (ADR-008).

### 6.6 Health

Before each exchange, an idle connection is looked at without waiting: a
zero-timeout `stream_select()` and, when the socket reads as ready while no
reply is due, `feof()`, which peeks below PHP's buffer and, on TLS, at the
next record, so a closing alert counts as the end. A socket the server
closed (a restart, an idle timeout, `CLIENT KILL` after a failover) is
replaced before anything is sent; bytes that wait, a push, stay unread.
Under Sentinel the router finds the primary again first (§7.2). The look
costs one non-blocking `select` per exchange; it cannot see a half-open
connection, whose peer vanished without closing it: a ping in the same round
trip as the next command after an idle period (default 30 s) answers that,
and arrives with the failover suite (M8, §18).

## 7. Topologies

### 7.1 Standalone

One endpoint; `MOVED` or `ASK` from it means the server is a cluster node and
raises RD_4706 with the advice to configure cluster mode.

### 7.2 Sentinel

Inputs: a `SentinelService`, the configuration's endpoint (§10.1): the
service name, the Sentinels in order, and optional Sentinel credentials,
which are not the primary's. Algorithm (redis.io "Sentinel client spec"):

1. Ask each Sentinel in order, on a connection of its own with a connect
   budget of at most 250 ms, its credentials, database 0, no persistent
   socket and no key prefix, closed after the answer. One that does not
   answer (refused, timed out, reset, a reply that breaks the protocol) is
   skipped; one that answers an error (wrong credentials, no `SENTINEL`
   command) ends the search with that error, and so does the operation's
   deadline.
2. `SENTINEL get-master-addr-by-name <service>`: an address, or `null` (try
   the next Sentinel). The first Sentinel that names an address moves to
   the front of the list, the others keeping their order.
3. Connect to the address with `ROLE` as the handshake's last command
   (§4.5); it must answer `master`, or the handshake fails with RD_4732 and
   the socket closes, nothing of the caller's sent. Then wait 250 ms and
   restart at 1, until the operation deadline; without one, until a
   primary answers.
4. Re-run 1–3 whenever the connection is gone (closed, failed, or closed by
   the server while idle, §6.6, as a Sentinel closes the clients of a
   primary it demotes) and on the triggers of §7.4.

Errors: RD_4730 when no Sentinel answered, with the service as the node and
how the last Sentinel failed; RD_4731 when every Sentinel that answered
said `null`; RD_4732 when `ROLE` never matched before the deadline. A
primary at a new address gets a connection of its own; the one to the old
address is closed already, since the router asks again only once it is
gone. A read that the preference sends to a replica (ADR-013) takes one of
`SENTINEL replicas <service>`, each verified with `ROLE`: one that is still
making its first copy is passed over. In workers, an optional listener
subscribing to `+switch-master` arrives with the subscriber (M5).

### 7.3 Cluster

- Seeds: one or more endpoints (`ClusterSeeds`, or a cluster DSN, §10.2);
  tried in random order, after the nodes of the map.
- Map: `CLUSTER SHARDS` (7.0+; with node health, role, endpoint, hostname,
  and on Valkey 9.1+ availability zone), else `CLUSTER SLOTS`. Stored as
  sorted slot ranges per primary with replicas; lookups by binary search.
  A replica counts only while its health is `online`; under TLS a node's
  port is its `tls-port`; a node without an address is the host of the node
  that answered. Each node's connection takes the client's options.
- `MOVED <slot> <endpoint>:<port>`: set the slot's owner, follow, schedule a
  refresh. Empty endpoint: same host, given port.
- `ASK <slot> <endpoint>:<port>`: send `ASKING` and the command to that node
  once, in one round trip; do not change the map.
- More than 5 redirects of one command: RD_4700; in a batch, each command
  counts its own.
- Unassigned slot: refresh once; still unassigned: RD_4701.
- Refresh: single-flight (it runs inside the call that needs it), at most
  one per 100 ms; a refresh no node answers keeps the old map and leaves it
  to read again, and with no map at all the call ends with RD_4702. The
  nodes of the map serve as sources first, then the seeds.
- A cluster serves database 0: the cluster DSN takes no path and no `db`
  (RD_4600). Valkey's databases in cluster mode (ADR-011) come later
  (§19).

### 7.4 Rediscovery triggers

| Signal | Sentinel | Cluster |
| --- | --- | --- |
| `READONLY` from the node used as primary | resolve again | refresh |
| `LOADING`, `MASTERDOWN` on the primary | resolve again after back-off | refresh |
| refused or reset connection to a known node, or one the server closed while idle (§6.6) | resolve again | refresh |
| `MOVED` | — | update slot, refresh |
| more than 3 `MOVED` in one operation | — | refresh before continuing |
| `CLUSTERDOWN`, unassigned slot | — | refresh, back off |
| `+switch-master` (listener) | invalidate | — |

### 7.5 Multiple endpoints

`MultiEndpointRouter` holds an ordered list of routers (one per independent
database) and one `CircuitBreaker` per endpoint; it uses the highest-priority
endpoint whose breaker is closed, health-checks the others on the caller's
schedule (PHP-FPM) or a timer (workers), and fails back when a better endpoint
recovers (ADR-022).

## 8. Execution

### 8.1 Single commands

`Client::execute(Command)` and the typed methods: validate arguments,
extract keys (§5.3), apply the prefix (§13.6), pick the node (§7, §8.4), send
within the deadlines (§6.3), decode, and follow redirects and retries (§8.5).

The typed methods (ADR-026) build their command, run it through
`execute()`, so deadlines, retries and the key prefix apply alike, and read
the reply with `Core\Command\ReplyShape` as the one shape they document,
the same in RESP2 and RESP3 (S32): a double RESP2 sends as a string is a
float, a yes-or-no integer a bool, a missing value null. A reply of another
shape is RD_4652, `Executed`. Their arguments are checked before sending
(RD_4760); options with several forms are value objects of `…\Command`.
A reply that mixes sentinels into a number becomes a result (ADR-014):
`TTL` and its kin read as `ValueObject\Expiration`, a missing key, a key
without an expiry, or the value. A yes-or-no option is a named value
(`Overwrite::Yes` for `REPLACE`), and a cursor command is a generator over
every page (`scan()`), its arguments checked at the call. Field names
stay strings where a reply holds several (`ValueObject\HashFields`,
`hscan()`'s keys): PHP would hold the field `"7"` as the integer key 7
(ADR-004). A negative count that allows repeats is `Distinct::No`. A
reply with one integer code per hash field reads as one result per field
in the order asked (`ExpiryOutcome`, `PersistOutcome`, `Expiration`); an
empty reply, which Redis's schema of those commands gives for a missing
key, reads as missing for each field, and any other count is RD_4652.
A typed blocking method takes a `Command\Block`: some seconds, which
`execute()` adds to the call's default deadline as for any blocking
command, or `Block::forever()`, block time 0, which runs the call with
`Deadline::none()` (ADR-009). Members with scores read as
`ValueObject\ScoredMember` from RESP3's pairs of a string and a double and
from RESP2's flat list of strings alike, and a score as a float.

`execute(Command $command, ?Deadline $deadline = null, Idempotent
$idempotent = Idempotent::No): mixed` returns the value of the reply
(ADR-004) and throws the exception of an error reply's code (§9.2), after
the retries of §8.5 within the call's deadline. The call's deadline is the caller's, or the configured
operation budget; a blocking command adds its block time, read by
`Core\Catalog\BlockTime` where the official argument schemas put it, to
its reply's read budget and to that default deadline, never to a deadline
the caller passed. A block time of 0 waits without end and is refused unless
the deadline is `Deadline::none()` (RD_4760). Before sending, `execute()`
refuses (RD_4762) Pub/Sub, which holds a connection of its own (ADR-018);
`SELECT`, `AUTH`, `HELLO`, `RESET` and `QUIT`, which change what the client
keeps for its connection and the handshake restores; `MONITOR`, `SYNC`,
`PSYNC` and `CLIENT REPLY`, after which the server no longer sends one reply
per command; and `MULTI`, `EXEC`, `DISCARD`, `WATCH` and `UNWATCH`, which
`transaction()` sends itself (§8.3).

### 8.2 Pipelines

`$client->pipeline(Command ...$commands): PipelineResult`. Commands are
grouped by node, every group is written before any reply is read, replies
are read node after node once every group is written, and results are
returned in submission order. A redirect re-sends only the redirected command. An error
is a `Reply\ErrorReply` at its position; `PipelineResult::throwFirstError()`
throws what `execute()` would have thrown for it. Commands `execute()`
refuses are refused here too, and so are blocking commands (RD_4762), unless
the batch goes through `blockingPipeline(?Deadline $deadline, Command
...$commands)`: each blocking command adds its block time to its reply's
read budget and, with no deadline given, to the batch's default deadline; a
block time of 0 needs `Deadline::none()`. A batch runs again by the rules of
§8.5 when the server ran none of it, or when every command only reads. An
empty batch sends nothing. In M2, one server: the whole batch is one write
and one read in order. In a cluster, each command goes where §8.4
sends it; one split by slot or sent to several nodes keeps one position,
its replies merged as §8.4 says. A partial cluster operation whose aggregate
outcome cannot be proved rejected or not sent raises RD_4707 rather than
returning a misleading per-node rejection.

### 8.3 Transactions

`$client->transaction(callable $build, list<string> $watch = []):
TransactionResult`, where `$build` returns the commands to queue. In a
cluster, every key (watched and used) must share a slot, checked before
sending (RD_4703). The client sends `WATCH` (if any), runs `$build`, whose
reads through the client see the watched values, and sends `MULTI`, the
commands and `EXEC` in one round trip. In a cluster, `WATCH` goes to the
primary of the watched keys' slot; the queued keys are checked against it
after `$build`, before `MULTI`, and a mismatch sends `UNWATCH` before
RD_4703. A transaction without keys goes to a primary at random. `EXEC` nil is
`TransactionResult::aborted()`; `EXECABORT` throws RD_4678 naming the
queued command the server refused, with its words; an error inside `EXEC`
is an `ErrorReply` at its position (the other commands ran, as Redis
defines). A `WATCH` lives on one socket: when that socket closed before
`EXEC`, the result is aborted with nothing sent, and a transaction with
`WATCH` never runs again by itself (its new socket would not hold the
`WATCH`); one without runs again only when it was not sent. When `$build`
throws, the client sends `UNWATCH` before the exception goes on. The
queued commands follow the batch rules of §8.2, blocking ones refused, and
`execute()` refuses `MULTI`, `EXEC`, `DISCARD`, `WATCH` and `UNWATCH`
(RD_4762): `transaction()` sends them.

### 8.4 Policies in cluster

| Tip | Behaviour |
| --- | --- |
| none, keyless | a random primary (or replica per read preference) |
| none, keyed | the node of the keys' slot; all keys must share one slot |
| `request_policy:multi_shard` | split by slot: each part keeps the words before the first key, a key count where the command has one (`MSETEX`), its keys with the words that go with each (`MSET`'s values) and the words after the last key; parts written together; merged |
| `request_policy:all_shards` | every primary |
| `request_policy:all_nodes` | every primary and replica |
| `request_policy:special` | a dedicated implementation: `SCAN` walks the primaries in the order of their first slots, its cursor `<first slot>-<cursor>`, `0` to start and at the end (`ClusterScan`); any other command of the policy (Valkey's `CLUSTERSCAN`, `HOTKEYS`) is refused (RD_4762) until it has one |
| `response_policy:one_succeeded` | first non-error reply; all errors → first error |
| `response_policy:all_succeeded` | any error → that error; else one reply |
| `response_policy:agg_logical_and` / `agg_logical_or` | logical AND / OR of integer replies, element-wise for arrays; any error → that error |
| `response_policy:agg_min` / `agg_max` / `agg_sum` | numeric aggregate, element-wise for arrays; any error → that error |
| `response_policy:special` | per command: `RANDOMKEY` a key of a node that has one, at random; the others (`INFO`, `MEMORY STATS`, `LATENCY …`, `FUNCTION STATS`) each node's reply by node; any error → that error |
| none, keyed, multi-slot reply | replies in the order of the input keys |
| none, keyless, aggregate reply | concatenation in node order; a reply that is no array: the first node's |

### 8.5 Retries

| Failure | Execution | Retried |
| --- | --- | --- |
| connect refused, unresolved, connect timeout, TLS handshake failed | not sent | yes |
| write failed before the command's last byte; any I/O failure of the handshake | not sent | yes |
| `MOVED`, `ASK` | rejected | followed, not counted |
| `TRYAGAIN`, `CLUSTERDOWN`, `LOADING`, `MASTERDOWN` | rejected | yes, with back-off |
| `READONLY` | rejected | yes, after rediscovery; a standalone client surfaces it (ADR-010) |
| read timeout, reset or EOF after sending | unknown | only read-only commands, or calls marked `Idempotent::Yes` |
| cluster sibling dispatched before a node-local rejection or not-sent failure | aggregate unknown (RD_4707) | only when the entire call is independently idempotent |
| `NOAUTH`, `WRONGPASS` | rejected | once, after re-authentication with fresh credentials from a provider (ADR-016, M7); never with fixed credentials |
| `BUSY`, `OOM`, `NOPERM`, validation and conflict errors | rejected | no |

Defaults: 3 attempts; full-jitter exponential back-off from 50 ms, capped at
1 s; never past the operation deadline. The policy is replaceable through
`KaririCode\Contract\Resilience\RetryPolicy`.

`Core\Execution\DefaultRetryPolicy` is this table. Its `shouldRetry()` reads
the failure's diagnostics, which every failure of an exchange carries
(`Exception\ExchangeFailure`): the execution, the attempt, and whether the
call may run twice (`idempotent`: the catalog flags the command `READONLY`
with every key specification `RO`, §5.1, or the call passed
`Idempotent::Yes`). Whatever the configured policy says, the client never
repeats a call that may have run unless it may run twice, never waits a
delay that would reach the operation's deadline, and, standalone, surfaces
`READONLY`. A call runs again on a new connection when the failure
discarded the old one (§6.1), on the same one after an error reply. The
exception that ends a call is the last attempt's, its `attempt` counting
the attempts made.

A node-local rejection or not-sent diagnostic never proves that a sibling
part of a cluster operation did not execute. After any sibling dispatch,
RD_4707 retains the original failure as its cause and classifies the aggregate
execution as unknown. A failing merge with a successful sibling has the same
classification. Pending connections are discarded, and a non-idempotent
aggregate is never replayed, regardless of a configured retry policy.

### 8.6 Scripts and functions

`Script` (source, SHA1 computed once) runs through `$client->runScript(Script
$script, list<string> $keys = [], list<string|int|float> $arguments = [])`
with `EVALSHA`; on `NOSCRIPT` the client sends `EVAL` with the same keys and
arguments and continues. Read-only scripts (`Script::readsOnly()`) use
`EVALSHA_RO`/`EVAL_RO` (7.0+), may be retried like any read (§8.5) and may
go to replicas. The keys take the key prefix (§13.6); what the script
returns is the server's, prefix included.
`FCALL`/`FCALL_RO` route by their keys. In a cluster, all keys of a script
share one slot (RD_4703). `SCRIPT LOAD` fans out to all nodes when asked
explicitly.

## 9. Errors

Every message starts with `[RD_<code>]`. The failures of a connection,
RD_4620 to RD_4629, carry `Diagnostics` (§9.3); those of the protocol carry
the offset or the limit, and those of the configuration name the option. Families from kariricode/exception, chosen by the
answer an edge gives (Specification ADR-001): no code is a fault of the
application's caller. Runtime when a later call may succeed,
DeadlineExceeded when a time budget ran out, Configuration when only a
change of configuration or of the calling code fixes it (ADR-027).

### 9.1 Codes

| Code | Name | Family | Cause |
| --- | --- | --- | --- |
| 4600 | `DsnMalformed` | Configuration | the DSN does not follow §10.2 |
| 4601 | `DsnSchemeUnsupported` | Configuration | a scheme outside §10.2 |
| 4602 | `DsnParameterUnknown` | Configuration | a query parameter outside §10.3 |
| 4603 | `OptionInvalid` | Configuration | an option out of range |
| 4604 | `OptionsConflict` | Configuration | options that cannot be combined |
| 4605 | `TlsUnavailable` | Configuration | `rediss` without ext-openssl |
| 4606 | `PrefixInvalid` | Configuration | a prefix over 256 bytes or with whitespace or control characters |
| 4607 | `ProfileUnknown` | Configuration | a profile name outside §10.5 |
| 4608 | `CapabilityMissing` | Configuration | the server lacks a feature the call requires |
| 4620 | `ConnectionRefused` | Runtime | TCP refused or the socket path is missing |
| 4621 | `HostUnresolved` | Runtime | DNS failure |
| 4622 | `ConnectTimedOut` | DeadlineExceeded | connect budget spent |
| 4623 | `TlsHandshakeFailed` | Runtime | certificate, host name or protocol mismatch |
| 4624 | `WriteTimedOut` | DeadlineExceeded | the socket did not accept the bytes in time |
| 4625 | `ReadTimedOut` | DeadlineExceeded | no complete reply in the read budget |
| 4626 | `ClosedByPeer` | Runtime | EOF while a reply was pending |
| 4627 | `ConnectionReset` | Runtime | reset or broken pipe |
| 4628 | `IllegalConnectionState` | Configuration | a transition §6.1 forbids (a defect) |
| 4629 | `OperationDeadlineExceeded` | DeadlineExceeded | the whole call's budget |
| 4630 | `ProtectedMode` | Configuration | `DENIED` from a server in protected mode |
| 4631 | `PoolExhausted` | Runtime | no connection available in a bounded pool |
| 4650 | `MalformedFrame` | Runtime | a rule of §4.2 broken |
| 4651 | `ReplyLimitExceeded` | Runtime | a limit of §4.3 exceeded |
| 4652 | `UnexpectedReply` | Runtime | a reply of another shape than the command documents |
| 4653 | `Resp3Unavailable` | Configuration | RESP3 required and the server cannot switch |
| 4660 | `ServerError` | Runtime | an error reply this table does not map |
| 4661 | `CommandRejected` | Configuration | `ERR` unknown command, wrong number of arguments, syntax error, not an integer or out of range |
| 4662 | `WrongType` | Configuration | `WRONGTYPE` |
| 4663 | `NotAuthenticated` | Configuration | `NOAUTH` |
| 4664 | `WrongCredentials` | Configuration | `WRONGPASS`, `ERR invalid password` |
| 4665 | `PermissionDenied` | Configuration | `NOPERM` |
| 4666 | `OutOfMemory` | Runtime | `OOM` |
| 4667 | `MaxClientsReached` | Runtime | `ERR max number of clients reached` |
| 4668 | `ServerLoading` | Runtime | `LOADING` |
| 4669 | `ScriptBusy` | Runtime | `BUSY` |
| 4670 | `ReadOnlyReplica` | Runtime | `READONLY` |
| 4671 | `MasterDown` | Runtime | `MASTERDOWN` |
| 4672 | `ClusterDown` | Runtime | `CLUSTERDOWN` |
| 4673 | `TryAgain` | Runtime | `TRYAGAIN` |
| 4674 | `CrossSlot` | Configuration | `CROSSSLOT` from the server |
| 4675 | `PersistenceFailed` | Runtime | `MISCONF` |
| 4676 | `NotEnoughReplicas` | Runtime | `NOREPLICAS` |
| 4677 | `ScriptNotFound` | Configuration | `NOSCRIPT` outside the script helper |
| 4678 | `TransactionDiscarded` | Configuration | `EXECABORT` |
| 4679 | `GroupExists` | Configuration | `BUSYGROUP` |
| 4680 | `GroupNotFound` | Configuration | `NOGROUP` |
| 4681 | `KeyExists` | Configuration | `BUSYKEY` |
| 4682 | `ProtocolUnsupported` | Configuration | `NOPROTO` |
| 4700 | `RedirectLimitExceeded` | Runtime | more than the allowed redirects |
| 4701 | `SlotUnassigned` | Runtime | no node serves the slot after a refresh |
| 4702 | `TopologyUnavailable` | Runtime | no seed or known node answered |
| 4703 | `KeysSpanSlots` | Configuration | a transaction, script or single-slot command with keys in several slots, caught before sending |
| 4704 | `KeysUnknown` | Configuration | a command whose keys cannot be found where they are needed: under a key prefix, and in a cluster; marking them with `Key` fixes it |
| 4705 | `NoReplicaAvailable` | Runtime | read preference `Replica` and none is healthy |
| 4706 | `ClusterRedirectUnexpected` | Configuration | `MOVED` or `ASK` on a client not configured for cluster |
| 4707 | `PartialClusterExchange` | Runtime | sibling dispatch precludes a rejected or not-sent aggregate outcome |
| 4730 | `SentinelUnreachable` | Runtime | no Sentinel answered |
| 4731 | `SentinelMasterUnknown` | Configuration | every Sentinel that answered said `null` for the service |
| 4732 | `RoleMismatch` | Runtime | the address never answered the expected `ROLE` |
| 4750 | `CredentialsUnavailable` | Runtime | the provider failed |
| 4751 | `ReauthenticationFailed` | Configuration | fresh credentials were refused |
| 4760 | `ArgumentInvalid` | Configuration | an argument refused before sending |
| 4761 | `CommandNameInvalid` | Configuration | an empty or malformed command name |
| 4762 | `CommandNotAllowed` | Configuration | a command the context forbids (blocking in a pipeline, `FLUSHDB` under a prefix, `SUBSCRIBE` through `execute()`) |
| 4780 | `SubscriptionsLost` | Runtime | resubscription did not complete within its deadline |
| 4790 | `SessionLockTimedOut` | DeadlineExceeded | the session lock was required and not acquired in time |

4683–4699, 4708–4729, 4733–4749, 4752–4759, 4763–4779, 4781–4789 and
4791–4799 are reserved.

### 9.2 Mapping server errors

The first word of an error reply selects the code: `WRONGTYPE`, `NOAUTH`,
`WRONGPASS`, `NOPERM`, `OOM`, `LOADING`, `BUSY`, `READONLY`, `MASTERDOWN`,
`CLUSTERDOWN`, `TRYAGAIN`, `CROSSSLOT`, `MISCONF`, `NOREPLICAS`, `NOSCRIPT`,
`EXECABORT`, `BUSYGROUP`, `NOGROUP`, `BUSYKEY`, `NOPROTO`, `DENIED`; `MOVED`
and `ASK` are handled by routing, and on a client not configured for a
cluster they are RD_4706. For `ERR`, the message selects `CommandRejected`
(`unknown command`, `unknown subcommand`, `wrong number of arguments`,
`syntax error`, `value is not an integer or out of range`, and `SELECT`'s
`DB index is out of range` and `not allowed in cluster mode`),
`MaxClientsReached`, or `WrongCredentials` (`invalid password`, and `AUTH`
to a server without a password); any other `ERR`, and any other first word,
is `ServerError`.

`ErrorReply::code()` is this mapping. `Connection::valueOf()` turns a whole
reply that is an error into the exception of its code, with the execution
`Rejected`, and is the one place that does; an error inside an aggregate
stays an `ErrorReply` at its position. The diagnostics keep the server's
words cut at their first quotation mark, where the server starts repeating
the command (`unknown command 'X', with args beginning with: 'Y'`), since an
argument may be a secret (E-047); a cut ends with an ellipsis.

### 9.3 Diagnostics

| Field | Content |
| --- | --- |
| `node` | address and port, role, server family and version when known |
| `command` | name and subcommand, never arguments |
| `phase` | connect, handshake, write, read |
| `elapsedMs`, `limitMs` | time spent and the budget that applied |
| `bytesWritten`, `bytesRead` | for the failed exchange |
| `attempt`, `redirects` | counts within the operation |
| `execution` | `NotSent`, `Rejected`, `Unknown`, `Executed` |
| `idempotent` | whether the call may run twice: its command only reads, or the call passed `Idempotent::Yes` (§8.5) |
| `serverError` | prefix and message, with any echo of arguments cut |
| `systemError` | the operating system's or the TLS library's words for a failed connect, write or read |

`ValueObject\Diagnostics` holds them; what was not measured reads as a first
attempt with nothing sent, no limit and no words.

## 10. Configuration

### 10.1 `ClientConfig`

| Option | Default | Notes |
| --- | --- | --- |
| `endpoint` | required | an `Endpoint` (one node); a `SentinelService` (§7.2): the service, its Sentinels and their credentials; or `ClusterSeeds` (§7.3), the nodes a cluster is found through; multiple endpoints (M7) join this union |
| `database` | 0 | not 0 in cluster unless the server supports it |
| `credentials` | none | `StaticCredentials` or a `CredentialsProvider` |
| `protocol` | `auto` | `auto` (RESP3, fall back), `resp3` (required), `resp2` |
| `clientName` | none | `CLIENT SETNAME` |
| `timeouts` | 1,000 / 2,000 / 5,000 ms | connect / read / operation |
| `retry` | `DefaultRetryPolicy` (3 attempts) | any `RetryPolicy` |
| `readPreference` | `Primary` | ADR-013 |
| `zone` | from `HELLO` or none | availability zone of this client |
| `tls` | off (`rediss` turns it on) | verification always required |
| `persistent` | off | reuse with `RESET` across requests |
| `prefix` | none | key prefix (§13.6) |
| `limits` | §4.3 | parser limits |
| `cache` | off | client-side cache (§13.2) |
| `events` | none | a PSR-14 dispatcher |
| `logger` | none | a PSR-3 logger for lifecycle warnings |
| `profile` | none | §10.5 |

### 10.2 DSN grammar

```text
dsn         = node-dsn / sentinel-dsn / cluster-dsn / unix-dsn
node-dsn    = ("redis" / "rediss") "://" [userinfo "@"] endpoint ["/" db] ["?" params]
sentinel-dsn= ("redis+sentinel" / "rediss+sentinel") "://" [userinfo "@"] endpoints "/" service ["/" db] ["?" params]
cluster-dsn = ("redis+cluster" / "rediss+cluster") "://" [userinfo "@"] endpoints ["?" params]
unix-dsn    = "unix://" [userinfo "@"] absolute-path ["?" params]
endpoints   = endpoint *("," endpoint)
endpoint    = host [":" port]            ; IPv6 in brackets; default port 6379 (26379 for Sentinels)
userinfo    = [username] [":" password]  ; percent-encoded; empty username means "default"
db          = 1*DIGIT
```

Schemes are lower case. A `userinfo` without `:` is a username (redis.io's
portable form writes the username before the password). In a Sentinel DSN
the `userinfo` is the primary's, the service name is percent-encoded, and
`sentinel_username` and `sentinel_password` are the Sentinels' credentials,
which no other form takes (RD_4600). A cluster DSN names its seeds,
separated by commas, and no path: a cluster serves database 0 (§7.3), and
a path or `db` is RD_4600.

### 10.3 Query parameters (closed list)

`protocol` (`2`, `3`, `auto`), `client_name`, `connect_timeout`,
`read_timeout`, `operation_deadline` (milliseconds), `read_preference`,
`zone`, `persistent` (`0`, `1`), `db` (Unix sockets only), `tls_ca_file`,
`tls_cert_file`, `tls_key_file`, `tls_min_version` (`1.2`, `1.3`),
`tls_verify` (`full` only), `sentinel_username`, `sentinel_password`,
`profile`. Any other parameter is RD_4602, and so is, until its milestone,
a parameter whose feature does not exist yet (`read_preference`, `zone`,
`profile`). Disabling TLS verification is rejected as RD_4603. Configure
the appropriate trusted CA instead.

### 10.4 Redaction

`Dsn`, `ClientConfig` and `Credentials` print secrets as `***` in
`__debugInfo()`, `describe()`, exceptions and events.

### 10.5 Profiles

| Profile | Sets | Verified against |
| --- | --- | --- |
| `elasticache` | TLS on; cluster through the configuration endpoint when cluster mode is on | AWS ElastiCache documentation (to verify before release) |
| `elasticache-serverless` | TLS on; cluster; readers on port 6380 as replicas; `CROSSSLOT`-safe multi-key splitting | phpredis #2724; AWS documentation (to verify) |
| `azure-oss` | TLS on; cluster (OSS policy); Entra ID provider suggested | Microsoft Learn (to verify) |
| `azure-enterprise` | TLS on; standalone endpoint (Enterprise policy) | Microsoft Learn (to verify) |
| `memorystore` | TLS per instance; cluster through the discovery endpoint | Google Cloud documentation (to verify) |
| `redis-cloud` | TLS on; standalone or OSS cluster API | redis.io (to verify) |

A profile sets defaults only; every value can be overridden and
`ClientConfig::describe()` shows the resolved configuration.

## 11. Security

- **TLS** always verifies the peer certificate and host name, with SNI and
  TLS 1.2 or later; mutual TLS through certificate and key files. Disabling
  verification is refused before transport use (RD_4603), in accordance
  with KaririCode Specification §23.3.
- **Secrets** never appear in logs, events, exceptions or reuse keys (§10.4).
- **Injection**: arguments are always bulk strings (§4.1); the key prefix
  cannot be escaped by a command (§13.6).
- **Hostile servers**: parser limits (§4.3) and strict validation (§4.2) bound
  memory and reject malformed frames; a protocol error poisons the
  connection.
- **Deserialization**: no `unserialize()` without an allow-list (ADR-015).
- **Threat model** (STRIDE by trust boundary): the network between the
  application and Redis (tampering and disclosure → TLS), the server
  (malformed or oversized replies → limits; redirects to unknown hosts → only
  hosts of the topology or announced by it), the configuration (secrets in
  DSNs → redaction), and other tenants (prefix escape → prefix from key
  specifications, `FLUSHDB` refused under a prefix).
- `SECURITY.md` carries the ASVS 5.0 map and the reporting process (Spec
  §24.5).

## 12. Observability

| Event | When | Main fields |
| --- | --- | --- |
| `CommandSucceeded` | a command or a fan-out completed | operation, node, duration, attempts, redirects, reply bytes |
| `CommandFailed` | a command failed | the same, plus code and execution |
| `PipelineCompleted` | a pipeline completed | commands, nodes, duration, errors |
| `ConnectionOpened`, `ConnectionClosed` | lifecycle | node, protocol, reused |
| `ConnectionPoisoned` | §6.1 | node, cause |
| `ConnectionAbandonedAfterFork` | §6.1 | old and new PID |
| `TopologyRefreshed` | §7.3 | trigger, duration, nodes, slot ranges |
| `MasterResolved` | §7.2 | service, address, Sentinel used |
| `RedirectFollowed`, `RetryScheduled` | §7.3, §8.5 | cause, target, delay |
| `ReadFellBackToPrimary` | ADR-013 | preference, reason |
| `SubscriptionsRestored` | ADR-018 | channels, duration |
| `CacheInvalidated`, `CacheFlushed` | §13.2 | keys or reason |
| `SessionConflictDetected` | §13.5 | session hash, mode |
| `UnknownPushReceived` | ADR-004 | push kind |

Field names follow OpenTelemetry's database conventions (ADR-023). No event
carries argument or reply values; key prefixes only when enabled.

## 13. Higher-level modules

### 13.1 Subscriber (ADR-018)

Dedicated connection; `subscribe`, `psubscribe`, `ssubscribe` and their
opposites; `listen(?Deadline)` yields `Message`; resubscribes after any
reconnect; sharded channels follow their slots; idle connections are pinged.

### 13.2 Client-side cache (ADR-017)

RESP3 only; `Default` or `OptIn` tracking on the same connection; capacity
in entries and bytes; maximum TTL 60 s; pending markers against the
in-flight race; flushed on close, poison, reset, `null` invalidation,
topology change and handshake replay; caches `GET`, `MGET` (per key), `HGET`,
`HGETALL`, `HMGET`, `SMEMBERS`, `SISMEMBER`, `EXISTS`, `STRLEN`, `ZSCORE`.

### 13.3 Locks and conditional writes (ADR-019)

`setIfEquals`, `setIfNotEquals`, `deleteIfEquals` (and digest variants)
choose the native command per server or a bundled script with the same
semantics; `Lock` with token, TTL, bounded acquisition, release and
extension; results are values (ADR-014).

### 13.4 Streams (ADR-021)

`StreamConsumer` reads with `XREADGROUP ... CLAIM` (Redis 8.4+) or
`XAUTOCLAIM` plus `XREADGROUP`; acknowledges with `XACKDEL` where available;
moves deliveries over the maximum count to a dead-letter stream;
`StreamProducer` adds with `IDMP` where available.

### 13.5 Session handler (ADR-020)

`RedisSessionHandler` with `Optimistic` (default), `Pessimistic` (writers
only, bounded wait 2 s, TTL 30 s, release by token) and `None` modes; lazy
writes through `updateTimestamp`; cluster-safe hash tags per session.

### 13.6 Key prefix (ADR-015)

Applied to every key position the catalog or `COMMAND INFO` gives, including
script `KEYS`; stripped from keys in replies; `SCAN MATCH` escaped; channels
only when configured; `FLUSHDB`, `FLUSHALL`, `DBSIZE`, `KEYS`, `RANDOMKEY`
refused under a prefix (RD_4762).

`Core\Execution\KeyPrefix` does it for `execute()`, and so for every typed
command. Keys come from the key specifications of the server's family, the
native extractors (§5.3) and the arguments marked with `Key`; the patterns
of `SORT` (`BY`, `GET`, never `BY nosort` or `GET #`) take the prefix too,
and slot-only arguments (a sharded channel) do not. A command the catalog
does not know needs its keys marked (RD_4704) until the run-time completion
of ADR-006 arrives. `SCAN` gets a `MATCH` pattern that starts with the
prefix, its glob characters (`*`, `?`, `[`, `]`, `\`) escaped, whether the
caller gave a pattern or not. Replies lose the prefix where they name keys:
the key of `BLPOP`, `BRPOP`, `BZPOPMIN`, `BZPOPMAX`, `LMPOP`, `BLMPOP`,
`ZMPOP` and `BZMPOP`, `SCAN`'s page, and the stream names of `XREAD` and
`XREADGROUP`, in RESP3's map as in RESP2's list. A key there without the
prefix is RD_4652, with the execution `Executed`, so the call never runs
again.

## 14. Ecosystem interface points

| Component | Seam | Change in that component |
| --- | --- | --- |
| kariricode/nosql | `Contract\KeyValue\RedisConnection` | `KaririRedisConnection` driver; cluster support returns |
| kariricode/cache | `Contract\CacheAdapter` | adapter over `Client`; optional client-side cache |
| kariricode/queue | `QueueDriver` | driver over `Client`; streams driver over `StreamConsumer` |
| kariricode/rate-limiter | `RateLimitStore` | store over `Script` |
| kariricode/circuit-breaker | `StateStore` | conditional writes instead of Lua where possible |
| kariricode/tenancy | cache scope | `Client::withPrefix()` per tenant |
| kariricode/observability | event bridges | `RedisBridge` |
| kariricode/runtime | worker events | close or reset connections on recycle |
| kariricode/eventloop, kariricode/async | event loop | `kariricode/redis-async` transport |
| kariricode/websocket, kariricode/sse, kariricode/notification | fan-out | `Subscriber` |
| kariricode/serializer | `Serializer` | `Codec` adapter |
| kariricode/configurator, kariricode/dotenv | configuration | `ClientConfig::fromDsn()` |
| kariricode/dependency-injection | providers | `RedisServiceProvider` |
| kariricode/contract | — | proposed `KeyValue\CommandRunner` port, after a second implementation (ADR-024) |

## 15. Scenario catalog

Test kinds: **U** unit over recorded traffic, **I** integration against real
servers, **F** failover (a server is killed or reconfigured during the test).

| ID | Scenario | Expected behaviour | Evidence | Test |
| --- | --- | --- | --- | --- |
| S01 | read timeout while a reply is pending | RD_4625 with node, command, elapsed, limit and bytes read; connection poisoned | phpredis #70, #1543 | U, I |
| S02 | server closes the socket mid-reply | RD_4626, execution `Unknown`; read-only commands retried | predis #32, #33 | U |
| S03 | connection refused, host not resolved | RD_4620 or RD_4621, execution `NotSent`, retried | redis.io error handling | U, I |
| S04 | server in protected mode answers `DENIED` | RD_4630 with the server's advice | redis.io `DENIED` | U |
| S05 | wrong password | RD_4664 at handshake, no protocol fallback | RESP3 spec, `HELLO` | U, I |
| S06 | persistent connection reused after a failed request | `RESET` and handshake replay; no stale reply read | predis #1629; phpredis #1222 | U, I |
| S07 | value with CR and LF inside a pipelined argument | sent as data; one command per command | CVE-2026-84372 | U |
| S08 | `fork()` after connecting | the child abandons the inherited connection and opens its own; the parent's keeps working | phpredis #474, #2491 | I |
| S09 | two persistent connections to databases 0 and 1 | never swapped; each has its own reuse key | phpredis #1920 | I |
| S10 | Sentinel failover during a worker's life | `READONLY` or refused connection triggers re-resolution; writes resume within the deadline | predis #1693; Laracasts | F |
| S11 | the first Sentinel is down | the next answers and moves to the front | Sentinel client spec | U, I |
| S12 | a Sentinel returns a stale address | `ROLE` check fails, wait, retry from step 1 | Sentinel client spec | U |
| S13 | cluster primary killed | `MOVED`/refused connection, map refreshed, writes resume | phpredis #2620, #2202 | F |
| S14 | resharding in progress | `ASK` followed with `ASKING`; `TRYAGAIN` retried with back-off | cluster spec | U, I |
| S15 | `MOVED` with an empty endpoint | same host, new port | cluster spec | U |
| S16 | unassigned slot | one refresh, then RD_4701 | cluster spec | U |
| S17 | primary restarted, still loading | `LOADING` retried with back-off within the deadline | amphp #67 | U, I |
| S18 | reads with `PreferReplica` and no replica | falls back to the primary with an event | ADR-013 | U |
| S19 | `PreferSameZone` on Valkey 9.1+ | reads go to replicas in the client's zone | Valkey 9.1 `CLUSTER SHARDS` | I |
| S20 | ElastiCache Serverless profile | TLS, cluster, readers at 6380, multi-key splitting | phpredis #2724 | U (recorded), manual check |
| S21 | `MGET` and `DEL` across slots | split per slot, merged in key order / summed | PR #57651; command tips | U, I |
| S22 | `JSON.SET` (module command) in a cluster | keys from `COMMAND INFO`, routed | predis #1095 | I (Redis 8) |
| S23 | RESP3 push between two replies | delivered to the listener; replies stay aligned | predis #1791 | U |
| S24 | Pub/Sub listener across a failover | resubscribed; `SubscriptionsRestored` | clue #55 | F |
| S25 | sharded channel whose slot moves | subscription moves with the slot | predis #1799 | I |
| S26 | invalidation arrives while a read is in flight | the reply is not cached | client-side caching reference | U |
| S27 | tracking connection lost | local cache flushed | client-side caching reference | U |
| S28 | stream consumer dies with pending entries | another consumer claims them after the idle time | ADR-021 | I |
| S29 | lock owner dies | the lock expires; release by another token is refused | ADR-019 | I |
| S30 | parallel requests of one session | readers never wait; writers follow the mode | magento2 #34758 | I |
| S31 | missing key | `null`, never `false` | Laravel false/null | U, I |
| S32 | the same call on RESP2 and RESP3 | the same PHP value | ADR-015 | I |
| S33 | reply larger than the bulk limit | RD_4651 before buffering the payload | ADR-005 | U |
| S34 | token expires on a live connection | `AUTH` with a fresh token, no reconnect | ADR-016 | U, I |
| S35 | `BLPOP 30` with a 2 s read timeout | waits 30 s plus the read budget; a dead node still fails in 2 s for other commands | predis #32 | I |
| S36 | a command added in a new server release | usable through the regenerated catalog and its builder | ADR-026 | U |

## 16. Verification

- Suites `tests/Unit`, `tests/Integration` and `tests/Conformance`
  (ADR-025); property-style cases (every split of a frame) live in the unit
  suite. From the milestone that delivers a scenario of §15 on, its tests
  name it in their docblock (`Scenario S33.`), and the conformance suite
  fails when a delivered scenario has none (M1: S07, S33).
- The integration suite runs against the servers `REDIS_ENDPOINT` and
  `VALKEY_ENDPOINT` name, the TLS port `REDIS_TLS_ENDPOINT` names, whose
  certificate authority `REDIS_TLS_CA` names (`tools/tls/certificates.sh`),
  and the Sentinel groups `REDIS_SENTINEL_DSN` and `VALKEY_SENTINEL_DSN`
  name (`tools/sentinel/group.sh`: a primary, a replica and three Sentinels
  each); its tests of kind F, in the group `failover`, reconfigure a group,
  so the mutation run, whose mutants run in parallel, leaves them out;
  CI builds the pinned tags of Redis, with TLS, and Valkey from source, with
  the commit checked. Skips are reported by name, and the
  catalog comparison runs only on the exact versions the catalog describes.
- Mutation score ≥ 80% (Infection), coverage ≥ 90% for `Core`, ≥ 80% overall.
- Instruction lanes `parser`, `encoder`, `hash-slot` and `pipeline` (a
  pipeline of 1,000 commands), counted by `kcode perf:cachegrind` in the
  `opcache` and `jit` modes within 1% of `tools/quality/devkit-instructions.json`
  (Spec §13.4, ADR-028); each checks its own total, which CI checks too,
  while the counts need the PHP build of the baseline.
- Before each release: regenerate the catalog from the newest server tags,
  re-verify the profiles of §10.5 against their providers' documentation,
  and record the result in `docs/quality/`.

## 17. Compatibility

SemVer over the `@api` tier (Spec §32.3). Within a major version: result
types of typed commands, the meaning of `null`, exception classes and codes
per cause, and event names and fields are stable. Not covered: message texts,
performance, the internal layout of generated files. PHP 8.4 and 8.5; servers
per the header table.

## 18. Milestones

| Milestone | Content | State |
| --- | --- | --- |
| M1 | protocol, catalog generator and key extraction, hash slots, error table | done (#2) |
| M2 | connections, handshake, deadlines, standalone client, typed core commands, pipelines, transactions, scripts | done (#4) |
| M3 | Sentinel: the primary of a service (§7.2), the idle-socket look (§6.6); replicas and read preference move to M4 | done (#6) |
| M4 | cluster: map, redirects, policies, cross-node pipelines; replicas and read preference (ADR-013) for Sentinel and cluster | done (#7) |
| M5 | Subscriber, client-side cache | planned |
| M6 | locks and conditional writes, streams, session handler | planned |
| M7 | credentials providers, profiles, events, multi-endpoint failover | planned |
| M8 | fuzz corpus, failover suite, performance gate, README, quality record → 1.0.0 | planned |
| After 1.0 | ecosystem pull requests (§14), `kariricode/redis-async`, generated builders for every command | planned |

## 19. Limits

There is no release yet; this specification describes the target of 1.0.0.

Limits of parts that are not written yet (§18):

- per-process client-side cache only (no sharing across PHP-FPM workers);
- single-instance locks only (no Redlock);
- smart client handoffs not enabled until their wire format is published;
- module commands are routed only when `COMMAND INFO` describes them or the
  caller marks the keys;
- profile values marked "to verify" in §10.5 are defaults, not guarantees.

Limits of the current revision, which the README's *Limits* section mirrors:

- a client of one server that gets a redirect of a Redis Cluster fails with
  `ClusterRedirectUnexpectedException`. Typed methods cover the string, key, hash, list, set and sorted-set families and the server
  basics; `execute()` takes any other command it admits;
- `execute()` refuses the commands that subscribe to Pub/Sub channels, `MONITOR`,
  and the ones that change the connection, such as `SELECT` and `AUTH`, which
  belong to `ClientConfig`;
- `blpop()` and the other pops remove the element, so a worker that stops before
  it ends the job loses it; `blmove()` keeps a copy in a second list, which the
  application clears;
- every call blocks the process until it ends: there is no transport for an
  event loop (ADR-018);
- a key prefix keeps names apart and is no access control: a script can reach
  any key it builds itself, so applications that do not trust each other need
  the server's ACL rules;
- a half-open connection, whose peer is gone without closing it, is found only
  when its next read times out (§6.6);
- some options need a newer server, which refuses them with its own error:
  `EXPIRE`'s conditions, `EXPIRETIME`, `LMPOP` and `BLMPOP` need Redis 7.0 or
  Valkey 7.2; a hash field's own expiry Redis 7.4 or Valkey 9.0; `HGETEX` and
  `HSETEX` Redis 8.0 or Valkey 9.0; `HGETDEL` Redis 8.0 or Valkey 9.1. The key
  condition of `HSETEX`, which only Valkey takes, goes through `execute()`;
- the catalog describes the pinned versions: a command that a newer server or a
  module adds is unknown to it (ADR-006);
- for a call the server refuses, the server sometimes reads a key count where
  this package reads none (§5.3);
- the parser accepts streamed aggregates only for arrays, sets and maps;
- a name lookup runs in the system resolver, whose own timeouts apply: the
  connect budget counts its time but cannot cut it short;
- a process created by `fork()` that inherits a TLS connection sends the TLS
  close alert on the shared socket when PHP frees it, which ends the
  parent's session: the parent's next exchange fails and is retried by the
  rules of §8.5, so connect after forking;
- two clients of the same configuration in one process share its
  persistent socket, as PHP shares persistent streams by key: `close()` on
  one closes the other's, whose next call opens a new one, and a `MULTI` or
  `WATCH` one leaves open is reset when the other opens; give each a client
  name of its own;
- a persistent client on a server that cannot `RESET` (before 6.2) closes
  its socket after each exchange, so a transaction with `WATCH` always
  reads as aborted there: use a client that is not persistent for it;
- a script's reply keeps the key prefix on any key it returns: the client
  cannot tell a key from a value in what a script computes;
- a persistent client registers a shutdown function, which PHP keeps until
  the process ends: a worker that builds a persistent client per job keeps
  one more each time, so keep one client per configuration;
- under a key prefix, a command the catalog does not know (a module's, or a
  newer server's) needs its keys marked with `Key` until the run-time
  completion of ADR-006 (`COMMAND INFO`) arrives;
- a replica of Redis answers nil for a key whose slot is moving to another
  primary, and no client can tell that from a missing key; one of Valkey
  answers `ASK`;
- in a cluster: database 0 only, until Valkey's databases in cluster mode
  (9.0+) are supported; `CLUSTERSCAN` and `HOTKEYS` are refused; a scan
  keeps `SCAN`'s guarantees on each primary, so a key that moves to another
  primary during the scan may be returned twice or not at all; a split
  `MSET` or `DEL` is not atomic across slots, as in the server;
- under Sentinel, a client finds a new primary when its connection fails or
  the server closes it, or on `READONLY`, `LOADING` or `MASTERDOWN`; the
  `+switch-master` listener that tells it sooner arrives with the
  subscriber (M5). Between a failover and the moment the Sentinels demote
  the old primary (about 8 s while it stays up), a connection to it still
  writes there, as with every Sentinel client;
- each new client asks the Sentinels on its first call: nothing is kept
  between PHP requests, so a short-lived worker pays that round trip per
  request;
- a persistent client keeps the socket to a primary that moved until its
  worker ends, since a later request cannot know the old address;
- the TLS options apply to the Sentinels and to the primary alike.
