# Changelog

All notable changes to kariricode/redis are documented here. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the
package uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- `ParserLimits::$aggregateElements` bounds a streamed array, set or map (RESP3
  `*?`, `~?` and `%?`) like one with a count: the reply is refused when it grows
  beyond the limit (a pair of a map counts twice). Before, such a reply grew
  until the memory ended.
- A `transaction()` with `watch` is aborted when the server closed the idle
  connection after `WATCH`, as SPEC-001 §8.3 says. The client noticed the closed
  socket only while sending, opened a new one and committed there, without the
  `WATCH`: a change that another client had made was overwritten.

### Documentation

- The README opens with what the client is for, its use cases and its feature
  families (Specification 4.11.0 §17.2, E-101). Connections, retries and the key
  prefix have their own sections in *Usage*, with a test that needs no server.
- SPEC-001 §19 separates the limits of the current revision, which the README
  repeats, from the limits of parts that are not written yet.

### Security assurance

- Refuse configurations that disable TLS peer or host name verification
  (RD_4603), including the former DSN option. Use a trusted CA file for
  private deployments. The component follows Specification §23.3; no
  unverified TLS mode is supported.
- `SECURITY.md` says what the current revision does and does not do, without
  milestone names, and lists the tests behind each control.

- Expose the existing rejection and fault-injection controls through the
  required `fail-closed` PHPUnit group (Specification §24.2), which
  `composer security` runs. It covers the refused commands, the key prefix and
  line breaks inside a value. No test assertion or runtime behavior is changed.

### Changed

- **`kariricode/exception` ^3.0 is required.** 2.x is no longer accepted, because its
  support ends. No class, family, code or message of the exceptions of this package
  changes with it.
- The package declares KaririCode Specification 4.11.1 (`extra.kariricode.spec`). Its
  quality record, [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md), was
  written against 4.11.0, whose rules for a library 4.11.1 does not change. CI runs
  the gates with KaririCode DevKit 1.15.0, pinned by version and SHA-256, and its own
  cognitive complexity rule, with the same ceiling of 15.

### Fixed

- **A long-running process with the tracing JIT reads its DSNs and cursors.** On PHP
  before 8.4.29, and 8.5 before 8.5.14, a valid DSN was refused with RD_4601 or RD_4603
  once the process had read more than about 127 of them, and a `SCAN` over a cluster
  began again at slot 0. The JIT lost what `preg_match()` had found (php-src GH-25359).
  It is off by default: only `opcache.jit=tracing` is affected.

- The parser's malformed-frame errors report the line that found the
  fault: a private helper built them, so all fifteen reported the helper's
  line. The conformance suite now refuses a method outside the exception
  classes that returns an exception, and a `throw` of what a method of the
  thrower built.
- The integration test of the server commands puts `maxmemory-samples`
  back in a `finally` and compares it with the value it found: a run that
  failed between the two writes left the server changed, and every later
  run failed on it.
- One final class per failure, as kariricode/exception sets (ADR-027,
  which corrects ADR-007): `MalformedFrameException`,
  `ReplyLimitExceededException`, `ArgumentRefusedException`,
  `InvalidCommandNameException` and `InvalidOptionException` replace
  `ProtocolViolationException`, `ArgumentException` and
  `ConfigurationException`. Each named constructor states one rule with a
  fixed text; no message repeats the rejected bytes, name or length (errata
  E-047); the offset and the limit are typed properties.
- No exception is a fault of the application's caller (ADR-027). A
  malformed frame or a reply over a limit was Protocol, so an edge answered
  HTTP 400 with the message and kariricode/circuit-breaker did not count it;
  both are now Runtime. A refused argument or command name was Validation,
  answered 422 with the command's name; both are now Configuration, as the
  ecosystem's misuse exceptions are. SPEC-001 §9.1 moves 25 codes out of
  the client-fault families, four of them raised in M1, and two from
  Runtime to Configuration (`DENIED` and a forbidden connection state),
  which only a change fixes. The conformance suite builds every named
  constructor and refuses one that `Category::of()` reads as a fault of
  the caller.

### Changed

- Specification 4.8.1 and Devkit 1.9.2, from 4.6.2 and 1.8.0: CI installs
  kcode 1.9.2 checked against its SHA-256, `extra.kariricode.spec` is
  4.8.1, PHP-CS-Fixer's set is spelled `@PER-CS3x0`, and the conformance
  suite reads the quality record of the declared version (QD-V480 for
  4.8.x).
- The key extractor gathers the positions of each key specification and
  merges them once after its loop, instead of copying the array on every
  specification (`KC-PERF-007`, which Devkit 1.9.0 added).
- The private helper that writes the words of `SET` is `wordsOfSet()`: as
  `setOptions()` it read as a setter that returns a value (Spec §18,
  E-089). The conformance suite now checks the promise of every name: a
  question returns a bool, a setter nothing or itself, a getter or a
  conversion something, and a property named as a boolean holds one;
  `setRange()` keeps the name Redis's `SETRANGE` imposes, with that reason
  recorded in the test.

### Added

- **Redis Cluster** (milestone M4). A client takes `ClusterSeeds` or a `redis+cluster://`
  DSN, reads the slot map, sends each command to the server that holds its key and
  follows a slot that moves. A pipeline, and an `MGET`, `MSET`, `DEL` and the like over
  many slots, is split by server and comes back in the caller's order; `SCAN` walks
  every primary. Keys in different slots are refused with RD_4703 where one server must
  have them all, and a split call that failed in part ends with RD_4707.
- **Reads from replicas**, in a cluster and under Sentinel: `ReadPreference` for the
  client, for one call, or as `read_preference` and `zone` in a DSN. The default is the
  primary.
- The design: SPEC-001, the client specification, and ADR-001 to ADR-026,
  written from three studies of the PHP clients and of Redis 8 and
  Valkey 9, with the official sources as the reference (`docs/`).
- Milestone M1, the layers that need no server:
  - `Core\Protocol\Parser`: every RESP2 and RESP3 type, streamed strings
    and aggregates, attributes set aside, pushes told from replies, any
    split of the bytes; the grammar checked and every header bounded by
    `Configuration\ParserLimits` before its payload is buffered
    (ADR-004, ADR-005).
  - `Core\Protocol\Encoder` and `ValueObject\Command`: commands as arrays
    of bulk strings, checked names, floats in the shortest decimal that
    reads back the same whatever the locale, NaN refused.
  - `Core\Catalog\CommandCatalog` over a table generated from the
    `src/commands/*.json` of Redis 8.12.2 and Valkey 9.2.2, with the
    commit and a SHA-256 of the sources recorded (`tools/catalog/`,
    ADR-006).
  - `Core\Catalog\KeyExtractor` and `NativeKeyExtractor`: the keys of a
    call as `COMMAND GETKEYS` reports them, for every key specification
    and for the commands the server marks incomplete.
  - `Core\Catalog\HashSlot`: CRC16 XMODEM slots with hash tags.
  - `Exception\RedisCode` (RD 4600–4799) and the first exception classes,
    on kariricode/exception's family bases (ADR-007).
- Unit, integration and conformance suites; the integration suite checks
  the parser, key extraction and the catalog against Redis 8.12.2 and
  Valkey 9.2.2 built from their pinned tags.
- The quality record of M1, `docs/quality/QD-V462-COMPLIANCE.md`: every
  automated gate, MSI 97.9 % with the equivalent mutants named, and the
  defects the comparison with the official sources revealed.
- Milestone M2:
  - `Configuration\ClientConfig`, `Dsn`, `Timeouts` and `TlsOptions`, and
    `ValueObject\Endpoint` and `Credentials`: the node and socket DSN forms
    read strictly (RD_4600 to RD_4606), the time budgets of ADR-009, TLS
    verified by default, secrets printed as `***` (ADR-016).
  - Their failures, one final class per failure in the Configuration family
    (ADR-027): `MalformedDsnException`, `UnsupportedSchemeException`,
    `UnknownParameterException`, `ConflictingOptionsException`,
    `TlsUnavailableException` and `InvalidPrefixException`, and the new rules
    of `InvalidOptionException`. No message repeats the DSN, a scheme or a
    parameter read from it, or a prefix.
  - `Core\Connection\Lifecycle`, the state machine of SPEC-001 §6.1 as a
    pure function over the state and the replies due: each command written
    and each reply read is one event, so a reply cannot be read for the
    wrong command, and a transition the table does not list is
    `IllegalConnectionStateException` (RD_4628, Configuration).
  - `ValueObject\Deadline`, an absolute instant on `hrtime()` for the
    connect, read and operation budgets of ADR-009, with `Deadline::none()`
    for a block time of 0; `ValueObject\Diagnostics`, the record of
    SPEC-001 §9.3, with the system's words for an I/O failure; and the enums
    `ConnectionState`, `ConnectionEvent`, `Phase` and `Execution`.
  - `Contract\Transport`, the only port that moves bytes, which reports a
    failure as a `ValueObject\IoFailure` instead of throwing.
    `Core\Connection\StreamTransport` implements it over PHP streams: TCP
    with `TCP_NODELAY`, Unix sockets, and TLS negotiated within what is left
    of the connect budget; every write and read waits only until its
    deadline, and PHP's warnings become the failure's words instead of
    reaching the application's handler. `Core\Connection\RecordedTransport`
    replays scripted traffic for tests (ADR-003).
  - `Core\Connection\Connection`: a batch of commands written whole and
    answered in order, every wait bounded by its own budget and the
    operation's deadline, pushes handed to a listener. Its failures are
    `ConnectionRefusedException`, `HostUnresolvedException`,
    `ConnectTimedOutException`, `TlsHandshakeFailedException`,
    `WriteTimedOutException`, `ReadTimedOutException`,
    `ClosedByPeerException`, `ConnectionResetException` and
    `OperationDeadlineExceededException` (RD_4620 to RD_4629), each with
    the diagnostics of SPEC-001 §9.3. On any doubt the connection is
    poisoned and the next exchange opens a new socket; after `fork()` the
    inherited socket is left to the parent. Scenarios S01, S02, S03 and
    S08 are delivered.
  - The mapping of SPEC-001 §9.2: `ErrorReply::code()` reads the code of an
    error reply, and `Connection::valueOf()` throws the exception of that
    code for a whole reply that is an error, one final class per code from
    RD_4660 to RD_4682, with RD_4630 for `DENIED` and RD_4706 for a cluster
    redirect, each with the server's words cut where they start repeating
    the command.
  - The handshake of SPEC-001 §4.5: `HELLO 3` with the credentials and the
    client name, `CLIENT SETINFO` with the library's name and version, and
    `SELECT`, in one round trip; RESP2 in a second one for a server that
    cannot switch, RD_4653 when RESP3 is required, and RESP2 alone when it
    is pinned. Wrong credentials are RD_4664 and never fall back. The
    `HELLO` reply is kept as `ValueObject\ServerInfo`. Scenarios S04 and S05
    are delivered.
  - `Client`, over one connection opened by the first call:
    `execute(Command, ?Deadline)` returns the reply's value, a missing key
    as `null`, and throws the exception of an error reply's code.
    `Core\Catalog\BlockTime` reads the block time of the fourteen blocking
    commands where the official schemas put it; it extends the reply's read
    budget and the default deadline, and a block time of 0 needs
    `Deadline::none()` (RD_4760). Pub/Sub, the commands that change the
    connection's state and those that change the reply count are refused
    before sending (`CommandNotAllowedException`, RD_4762). Scenarios S31
    and S35 are delivered.
  - The retries of SPEC-001 §8.5 (ADR-012): `Core\Execution\DefaultRetryPolicy`
    implements kariricode/contract's `RetryPolicy`. A call runs again when
    the server did not run it (a failed connect or TLS handshake, a write
    cut short, any I/O failure of the handshake, `LOADING`, `TRYAGAIN`,
    `CLUSTERDOWN`, `MASTERDOWN`), or when it may run twice: its command only
    reads, by the catalog's flags, or the call passes `Idempotent::Yes`
    (`Enum\Idempotent`). Three attempts by default, with full-jitter
    back-off from 50 ms capped at 1 s, set through `ClientConfig::$retry`
    and never past the operation's deadline. Whatever the policy, the client
    never repeats a call that may have run and may not run twice, and a
    standalone client surfaces `READONLY` (ADR-010). Every failure that
    carries diagnostics implements `Exception\ExchangeFailure`, and the
    diagnostics record the attempt and whether the call may run twice; the
    exception that ends a call is the last attempt's. Scenario S17 is
    delivered, and S02 and S03 now cover the retries too.
  - Persistent sockets (SPEC-001 §6.2, ADR-008): with `persistent`, the
    client takes back the process's socket of `ClientConfig::reuseKey()`
    (a SHA-256 of the node, the TLS settings, the user name, the database,
    the protocol and the client name, never the secret) and the owner's
    process ID. `Contract\Transport::open()` takes the key, and
    `StreamTransport` hands it to PHP for TCP, TLS, whose handshake a
    secured socket skips, and Unix sockets. Every handshake on such a
    socket starts with `RESET`; any other reply to it, and a reply to
    `HELLO 3` that is neither its map nor an error, discard the socket
    unread (`UnexpectedReplyException`, RD_4652), and the command runs on a
    new one. A server that lacks `RESET` gets its socket closed after each
    exchange. A socket left in the middle of an exchange is closed by a
    shutdown function, after a fatal error too (`Core\Connection\ShutdownGuard`
    holds the connection during each exchange), or by the next exchange;
    a command now counts as sent from its first byte. Scenarios S06 and
    S09 are delivered.
  - The key prefix of SPEC-001 §13.6 (ADR-015), `Core\Execution\KeyPrefix`:
    on every key a command names, found by the key specifications of the
    server's family, the native extractors and `Key` marks, script `KEYS`
    and `SORT` patterns included; off every key a reply names (the pops,
    `SCAN`'s page, `XREAD`'s streams in RESP2 and RESP3); `SCAN` kept inside
    it with the glob characters of the prefix escaped. Refused under a
    prefix, before sending: `FLUSHDB`, `FLUSHALL`, `DBSIZE`, `KEYS` and
    `RANDOMKEY` (RD_4762), and a command the catalog does not know without
    marked keys (`KeysUnknownException`, RD_4704, now Configuration: only
    marking the keys fixes it). A key outside the prefix in a reply is
    RD_4652, `Executed`.
  - Typed commands (ADR-026), starting with the string family:
    `Contract\StringCommands`, which `Client` implements through
    `Core\Command\StringMethods`: `get`, `set` (with `Command\Expiry` and
    `Command\SetCondition`), `swap` (`SET ... GET`), `getDel`, `getEx`,
    `getRange`, `setRange`, `append`, `strlen`, `incr`, `incrBy`, `decr`,
    `decrBy`, `incrByFloat`, `mget`, `mset` and `msetNx`. Arguments the
    server would refuse are refused before sending (RD_4760), and
    `Core\Command\ReplyShape` reads each reply as one shape, the same in
    RESP2 and RESP3; another shape is RD_4652. Scenario S32 is delivered.
  - The generic key family: `Contract\KeyCommands` through
    `Core\Command\KeyMethods`: `del`, `unlink`, `exists`, `expire`,
    `pexpire`, `expireAt`, `pexpireAt` (with `Command\ExpireCondition`),
    `ttl`, `pttl`, `expireTime` and `pexpireTime` (as
    `ValueObject\Expiration`, without the -2 and -1 sentinels, ADR-014),
    `persist`, `type` (null for a missing key), `rename`, `renameNx`, `copy`
    (`Enum\Overwrite` for `REPLACE`), `touch`, `scan` (a generator over every
    page, its arguments checked at the call), `keys` and `randomKey`.
  - The hash family: `Contract\HashCommands` through
    `Core\Command\HashMethods`: `hget`, `hset`, `hsetNx`, `hmget`,
    `hgetAll` (as `ValueObject\HashFields`, whose field names stay the
    strings the server sent, `"7"` included), `hdel`, `hexists`, `hlen`,
    `hkeys`, `hvals`, `hincrBy`, `hincrByFloat`, `hstrlen`, `hscan` (a
    generator of field and value, names as strings), `hrandField` and
    `hrandFields` (`Enum\Distinct` in place of a negative count).
  - Each hash field's own expiry, in the same family: `hexpire`,
    `hpexpire`, `hexpireAt` and `hpexpireAt` (with `ExpireCondition`, one
    `Enum\ExpiryOutcome` per field), `httl`, `hpttl`, `hexpireTime` and
    `hpexpireTime` (one `Expiration` per field), `hpersist` (one
    `Enum\PersistOutcome` per field), `hgetDel`, `hgetEx` (with `Expiry`)
    and `hsetEx` (with `Expiry` and `Command\FieldCondition` for `FNX` and
    `FXX`), on Redis 7.4 and 8.0 and Valkey 9.0 and 9.1 as each states.
    Every per-field reply gives one result per field in the order asked;
    an empty one, which Redis's schema documents for a missing key, reads
    as missing for each field.
  - `Expiration::$keyExists` is now `$exists`: it also describes a hash
    field.
  - The list family: `Contract\ListCommands` through
    `Core\Command\ListMethods`: `lpush`, `rpush`, `lpushX`, `rpushX`,
    `lpop`, `rpop`, `lpopCount`, `rpopCount`, `llen`, `lrange`, `lindex`,
    `lset`, `linsert` (`Enum\Placement`; null when the pivot is missing),
    `lrem` (`Enum\ListEnd` in place of a negative count), `ltrim`, `lpos`,
    `lposAll`, `lmove` and `blmove` (`Command\ListMove`), `lmpop`,
    `blmpop`, `blpop` and `brpop` (as `ValueObject\ListPop`).
    `Command\Block` says how long a blocking method waits: some seconds,
    added to the call's default deadline, or `Block::forever()`, which runs
    the call with `Deadline::none()`.
  - The set family: `Contract\SetCommands` through
    `Core\Command\SetMethods`: `sadd`, `srem`, `smembers`, `sismember`,
    `smismember` (one bool per member), `scard`, `spop`, `spopCount`,
    `srandMember`, `srandMembers` (`Distinct`), `smove`, `sdiff`,
    `sdiffStore`, `sinter`, `sinterCard`, `sinterStore`, `sunion`,
    `sunionStore` and `sscan`; a RESP3 set reads as the list RESP2 sends.
  - The sorted-set family: `Contract\SortedSetCommands` through
    `Core\Command\SortedSetMethods`: `zadd` (with `Command\ScoreCondition`:
    `NX`, `XX`, `GT`, `LT`, `XX GT`, `XX LT`), `zrem`, `zscore`,
    `zmscore`, `zincrBy`, `zcard`, `zcount`, `zrank`, `zrevRank`, `zrange`
    and `zrangeWithScores` by rank, `zrangeByScore` and
    `zrangeByScoreWithScores` (`Command\ScoreRange`, `Command\Limit`,
    `Enum\Order`), `zremRangeByRank`, `zremRangeByScore`, `zpopMin`,
    `zpopMax` and their counts, `bzpopMin`, `bzpopMax`, `zmpop`, `bzmpop`
    (`Enum\ScoreEnd`, as `ValueObject\SortedSetPop`), `zrandMember`,
    `zrandMembers` and `zscan` (member and score, the member a string).
    Members with scores read as `ValueObject\ScoredMember`, RESP3's pairs
    of doubles and RESP2's flat strings alike. The set operations and the
    lexical ranges go through `execute()` for now.
  - The server basics: `Contract\ServerCommands` through
    `Core\Command\ServerMethods`: `ping`, `echo`, `time` and `lastSave`
    (as `DateTimeImmutable` in UTC), `dbSize`, `info` (the report by
    section and field), `flushDb` and `flushAll` (`Enum\Flush`, or the
    server's default), `clientId`, `clientGetName`, `configGet`,
    `configSet`, `memoryUsage` and `objectEncoding`. `DBSIZE` and the
    flushes stay refused under a key prefix.
  - Pipelines (SPEC-001 §8.2): `Client::pipeline()` sends a batch in one
    round trip and returns a `ValueObject\PipelineResult`, a refused
    command as a `Reply\ErrorReply` at its position and
    `throwFirstError()` for callers that want the exception. Blocking
    commands are refused there (RD_4762) and taken by
    `blockingPipeline()`, which gives each its block time.
  - Transactions (§8.3): `Client::transaction()` sends `WATCH` when asked,
    runs the callable that returns the commands, and sends `MULTI`, the
    commands and `EXEC` in one round trip; a `ValueObject\TransactionResult`
    says committed or aborted, and `EXECABORT` throws RD_4678 naming the
    refused command. A transaction whose socket closed after `WATCH` reads
    as aborted with nothing sent, and a watched one never runs again by
    itself. `execute()` now refuses `MULTI`, `EXEC`, `DISCARD`, `WATCH` and
    `UNWATCH` (RD_4762).
  - Scripts (§8.6): `Core\Execution\Script` keeps a source and its SHA1;
    `Client::runScript()` sends `EVALSHA`, and `EVAL` when the server
    answers `NOSCRIPT`; `Script::readsOnly()` uses `EVALSHA_RO` and
    `EVAL_RO`.
  - Every typed method that returns a value, and `execute()` and the
    batches, are marked `@phpstan-impure`: PHPStan no longer takes two
    reads of the same key for the same value.
  - `Command::word()` is public: the word an argument is sent as. A whole
    float below 10^15 is now written in plain digits (`100`, not
    `1.0e+2`); both read as the same double on the server.
  - Instruction lanes for the request path (ADR-028): `parser`, `encoder`,
    `hash-slot` and `pipeline` (1,000 commands through the client and a
    recorded transport) in `tools/quality/`, declared in `devkit.php` and
    counted by `composer perf-cachegrind` in the `opcache` and `jit` modes
    within 1% of `tools/quality/devkit-instructions.json`, measured on PHP
    8.4.28. Each lane checks its own total, which CI checks by running each
    once, and PHPStan analyses them. The runs need OPcache loaded. Devkit
    1.9.1 counted the first lane while OPcache still kept its freshly
    written probe out of the cache, which moved that lane by 1.9% between
    two runs; Devkit 1.9.2 runs the lanes with
    `opcache.file_update_protection=0` (KaririCode-PHP/devkit#77, #78),
    and three runs with it gave every lane within 16 instructions of its
    baseline.
  - The quality record of M2, `docs/quality/QD-V480-COMPLIANCE.md` (Spec
    §29.4): every automated gate, the lanes, the equivalent mutants and the
    findings against the official sources.
- The integration suite also runs against a TLS port: CI builds Redis with
  TLS and `tools/tls/certificates.sh` writes a throwaway certificate
  authority for it. Each test server keeps its data in a folder of its own, since a
  `DEBUG RELOAD` writes the dataset there.
- Milestone M3, Sentinel (SPEC-001 §7.2, ADR-010):
  - `Configuration\SentinelService`: a service's name, its Sentinels in the
    order to ask them, and the Sentinels' credentials. `ClientConfig::$endpoint`
    is `Endpoint|SentinelService`, so a configuration names one node or one
    service; `ClientConfig::fromDsn()` reads `redis+sentinel://` and
    `rediss+sentinel://` (Sentinels on port 26379 by default, the service and
    the database in the path, the Sentinels' credentials from
    `sentinel_username` and `sentinel_password`, which no other form takes).
  - `Core\Routing\Router`, which the client asks for the primary before
    each attempt and tells each failure: `StandaloneRouter` for one node and
    `SentinelRouter`, which asks the Sentinels in order, moves the first that
    names the primary to the front, opens the node with `ROLE` as the
    handshake's last command, waits 250 ms and asks again while a failover
    ends, and asks again on `READONLY`, `LOADING`, `MASTERDOWN` and whenever
    its connection is gone. `SentinelUnreachableException` (RD_4730),
    `SentinelMasterUnknownException` (RD_4731) and `RoleMismatchException`
    (RD_4732) end a search. Scenarios S10, S11 and S12 are delivered.
  - An idle socket the server closed, by a restart, an idle timeout or a
    Sentinel's `CLIENT KILL`, is replaced before anything is sent instead of
    failing the next call (`Contract\Transport::isClosedByPeer()`, SPEC-001
    §6.6, ADR-008); `StreamTransport` reads a TLS closing alert as the end.
  - CI starts a Sentinel group of Redis and one of Valkey
    (`tools/sentinel/group.sh`) for the integration suite; the failover
    test, in the group `failover`, is left out of the mutation run.
  - Replicas and read preference move to M4 (SPEC-001 §18).
