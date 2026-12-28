# KaririCode Redis

[![CI](https://github.com/KaririCode-PHP/redis/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/redis/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)

Redis and Valkey client for PHP 8.4, built from the official RESP specification and command metadata.

## Contents

- [Status](#status)
- [Overview](#overview)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Protocol](#protocol)
- [Command catalog](#command-catalog)
- [Keys and slots](#keys-and-slots)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Status

No tagged release yet. This repository currently provides a development candidate through milestone M3; its release admission is incomplete. The design is in [`docs/`](docs/): the client
specification (SPEC-001) and 28 decision records. The code follows its
milestones (SPEC-001 §18), one pull request each. Milestone M1 delivered
the protocol, the command catalog, key extraction, hash slots and the error
table. Milestone M2 is complete: the client runs any command against one
server, over TCP, a Unix socket or TLS, with deadlines, the handshake, the
server's errors mapped, retries, persistent connections and the key prefix;
typed commands cover the string, key, hash, list, set and sorted-set
families and the server basics; pipelines, transactions and scripts run
too; and instruction lanes measure the request path. Milestone M3 adds
Sentinel: the client asks the Sentinels for the primary of a service and
follows a failover. The cluster comes next (M4). Use the development branch for evaluation only. Cluster/M4 is outside this candidate; do not deploy it as an admitted release.

## Overview

Three studies of the PHP clients that exist today (Predis, phpredis, Relay,
Valkey GLIDE for PHP, amphp/redis, clue/reactphp-redis and Credis) found the
same gaps: errors that do not say what failed, connections reused in an
unknown state, failover that does not recover in long-running workers,
Redis Cluster that refuses commands the client does not know, minor
releases that change behaviour, and server features (RESP3, client-side
caching, command metadata, compare-and-set without Lua) that no PHP client
uses.

This package answers them from the official sources first: the RESP2 and
RESP3 specifications, the documentation on redis.io, and the command
metadata of Redis and Valkey at pinned tags. Other clients are read as prior
art, never as the reference (ADR-001). Each decision record names the
evidence it answers.

## Features

What milestone M1 delivers:

- **A strict, bounded, incremental parser** for every RESP2 and RESP3 type,
  streamed strings and aggregates included, fed any split of the bytes.
  Attributes are set aside from the value and pushes are told from replies.
  Every header is checked against a limit before its payload is buffered.
- **An encoder that cannot inject**: commands are arrays of bulk strings,
  floats are written in the shortest decimal that reads back the same,
  whatever the locale, and NaN is refused.
- **A command catalog generated from the official metadata** of Redis
  8.12.2 and Valkey 9.2.2: arity, flags, key specifications, cluster tips,
  first version and deprecation of 516 commands and subcommands, one table
  per family. The generator records the commit and a SHA-256 of what it read.
- **Key extraction as the server does it**: every begin search and find
  rule of the key specifications, and native extractors for the seven
  commands whose specifications the server marks incomplete. The results
  are checked against `COMMAND GETKEYS` of both servers.
- **Hash slots** with hash tags, as the cluster specification defines them.
- **Coded exceptions** in block RD 4600–4799, on kariricode/exception's
  family bases, with messages that name the cause and the remedy.

What milestone M2 adds:

- **One connection per client, discarded on any doubt**: TCP, Unix sockets
  and TLS (peer and host name verification required; configure a trusted CA
  for private deployments). A timeout, an end of
  file, a reset or a malformed reply closes the socket, so a late reply is
  never read as another command's; after `fork()` the child opens its own.
- **One deadline per call**, bounding the connect, the handshake, the write
  and the read; a blocking command adds its block time, read where the
  official argument schemas put it.
- **The handshake in one round trip**: `HELLO 3` with the credentials and
  the client name, the library's name and version, and the database; RESP2
  when the server cannot switch, unless RESP3 is required.
- **Every error reply mapped to its exception**, with diagnostics that name
  the node, the command (never its arguments), the phase, the budget, the
  attempt and whether the command may have run.
- **Retries that never run a write twice**: a call the server did not run,
  or one whose command only reads, runs again after a full-jitter back-off
  inside its deadline; the policy is replaceable.
- **Persistent sockets taken back safely**: one per node, TLS settings, user,
  database, protocol, client name and process, so two databases never swap
  sockets; every checkout starts with `RESET` and the handshake in one round
  trip, a socket that still holds an earlier reply is discarded unread, and
  one left in the middle of an exchange is closed, at shutdown too.
- **A key prefix that reaches every key**: found by the key specifications,
  so script `KEYS` and `SORT` patterns get it, taken off the keys replies
  name (`BLPOP`, `SCAN`, `XREAD`), with `SCAN` kept inside it even when the
  prefix holds glob characters, and `FLUSHDB`, `KEYS` and their like
  refused under it.
- **Typed commands with one shape in both protocols**: strings, keys,
  hashes with each field's own expiry, lists, sets, sorted sets and the
  server basics, sentinels read as results (`Expiration`, `ExpiryOutcome`)
  and field and member names kept as strings.
- **Pipelines, transactions and scripts**: a batch in one round trip with
  each refusal at its position; `WATCH`, the caller's reads, then `MULTI` and
  `EXEC` in one round trip, aborted rather than run when the `WATCH` was
  lost; `EVALSHA` with `EVAL` once the server lacks the script.
- **A request path whose cost is measured**: the parser, the encoder, the
  hash slot and a pipeline of 1,000 commands each keep an instruction lane,
  counted under Valgrind with OPcache and with the JIT, within 1% of a
  committed baseline (ADR-028).

What milestone M3 adds:

- **Sentinel, step by step as redis.io specifies it**: the Sentinels asked
  in order on short-lived connections with a 250 ms connect budget, the one
  that answers moved to the front, the node they name opened with `ROLE`
  checked inside the handshake, and a 250 ms wait before asking again while
  a failover ends. Three distinct errors: no Sentinel answered (RD_4730),
  none knows the service (RD_4731), no node answered as a primary before
  the deadline (RD_4732).
- **A failover followed, not suffered**: `READONLY`, `LOADING` or
  `MASTERDOWN` from the primary, a refused connection, or the socket a
  Sentinel closes when it demotes a primary make the next attempt ask the
  Sentinels again; a socket the server closed while idle is replaced before
  a write is sent to it, over TLS too. A test forces a failover on real
  Redis and Valkey groups and writes through the same client.
- **One configuration, one place to go**: the endpoint is a node or a
  `SentinelService`, never both, from code or from a
  `redis+sentinel://` DSN; the Sentinels take their own credentials.

## Requirements

- PHP ^8.4
- [kariricode/contract](https://github.com/KaririCode-PHP/contract) ^2.16
  and [kariricode/exception](https://github.com/KaririCode-PHP/exception)
  ^2.1.11
- ext-openssl, suggested, for TLS connections

## Installation

The package has no published stable tag or Packagist package at this revision. To evaluate the development branch only, add the repository to a Composer project:

```bash
composer config repositories.kariricode-redis vcs https://github.com/KaririCode-PHP/redis
composer require kariricode/redis:1.x-dev
```

## Usage

### First result without a server

Save the following as `redis-protocol.php` in the Composer project root, then run `php -d zend.assertions=1 -d assert.exception=1 redis-protocol.php`. The protocol layer works offline: encode a command, read the server's bytes, find the keys of a call and verify their hash slot.

```php
<?php

declare(strict_types=1);

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\HashSlot;
use KaririCode\Redis\Core\Catalog\KeyExtractor;
use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\Core\Protocol\Parser;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Reply\Map;

require_once 'vendor/autoload.php';

// What a connection writes: one RESP array of bulk strings.
$bytes = (new Encoder())->encode(Command::of('zadd', 'board', 1.5, 'ana'));
assert($bytes === "*4\r\n\$4\r\nZADD\r\n\$5\r\nboard\r\n\$3\r\n1.5\r\n\$3\r\nana\r\n");

// What a connection reads, in any split: a RESP3 map, then a push.
$parser = new Parser();
$parser->feed("%2\r\n+server\r\n+valkey\r\n+proto\r\n:3\r\n>3\r\n+mes");
$hello = $parser->next()?->value;
assert($hello instanceof Map && ServerFamily::fromHello($hello->get('server')) === ServerFamily::Valkey);
assert($parser->next() === null);
$parser->feed("sage\r\n+news\r\n+hi\r\n");
assert($parser->next()?->isPush() === true);

// The keys of a call, as COMMAND GETKEYS reports them, and their slots.
$argv = ['MSETEX', '2', '{user:1}:name', 'Ana', '{user:1}:city', 'Crato', 'EX', '60'];
$spec = (new CommandCatalog())->resolve($argv, ServerFamily::Redis);
$keys = (new KeyExtractor())->extract($spec, $argv)->names($argv);
assert($keys === ['{user:1}:name', '{user:1}:city']);
assert(HashSlot::of($keys[0]) === HashSlot::of($keys[1]));

echo 'M1 works: ', count($keys), " keys in slot ", HashSlot::of($keys[0]), "\n";
```

### First client connection

For a local evaluation, start a disposable Redis or Valkey server bound to `127.0.0.1` on an unused port. For example, with Redis already installed, run this in a separate terminal and stop it with Ctrl+C when finished:

```bash
redis-server --bind 127.0.0.1 --port 16379 --save "" --appendonly no
```

Save this code starting at `<?php` as `redis-quickstart.php` and run `php -d zend.assertions=1 -d assert.exception=1 redis-quickstart.php`. It writes a uniquely named key with a 60-second expiry, verifies the read and deletion, and closes its own client. Do not point it at a shared service.

```php
// illustrative — requires the disposable local server above
<?php

declare(strict_types=1);

use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Expiry;

require_once 'vendor/autoload.php';

$client = Client::fromDsn('redis://127.0.0.1:16379/0?client_name=quickstart');
$key = 'kariricode:quickstart:' . bin2hex(random_bytes(8));
try {
    assert($client->ping() === 'PONG');
    assert($client->set($key, 'ana', Expiry::seconds(60)));
    assert($client->get($key) === 'ana');
    assert($client->del($key) === 1);
    assert($client->get($key) === null);
} finally {
    $client->close();
}
```

### Typed commands and raw execution

The client runs any command against one server and returns the reply in
PHP values: a missing key is `null`, a server error the exception of its
code. Typed methods cover the string, key, hash, list, set and
sorted-set commands and the server basics, each reading one shape in
RESP2 and RESP3; `execute()` takes any other. Each call has one deadline, and a blocking command adds its block
time to it (SPEC-001 §6.3, §8.1). A failed call runs again when the server
did not run it or its command only reads; `Idempotent::Yes` marks a write
that may run twice (§8.5).

```php
// illustrative: it needs a server
use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\ExpireCondition;
use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Command\SetCondition;
use KaririCode\Redis\Core\Execution\Script;
use KaririCode\Redis\Enum\Idempotent;
use KaririCode\Redis\Enum\Order;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;

$client = Client::fromDsn('rediss://cache.internal:6380/0?client_name=checkout');

$client->set('cart:42', 'ana', Expiry::seconds(600));                 // true
$client->set('lock:7', 'w3', Expiry::seconds(30), SetCondition::ifAbsent()); // false when held
$client->mget('cart:42', 'cart:43');                                 // ['ana', null]
$client->incrByFloat('balance:7', 2.5);                              // 2.5
$client->expire('cart:42', 900, ExpireCondition::ifLater());         // true: 900 s is later
$client->ttl('cart:43')->exists;                                  // false
foreach ($client->scan(match: 'cart:*') as $key) { /* each key, page by page */ }
$client->hset('user:7', ['name' => 'ana', 7 => 'seven']);            // 2
$client->hgetAll('user:7')->names();                                 // ['name', '7']: names stay strings
$client->hexpire('user:7', 60, ['7']);                               // [ExpiryOutcome::Set]: that field alone expires
$client->rpush('jobs', 'job:7');                                     // 1
$client->blpop(Block::seconds(5), 'jobs')?->elements;                // ['job:7'], or null after 5 s
$client->zadd('board', ['ana' => 98.5, 'bia' => 91]);                // 2
$client->zrangeWithScores('board', 0, 0, Order::Descending)[0]->member; // 'ana'

$client->execute(Command::of('SET', 'cart:42', 'ana', 'EX', 600)); // 'OK'
$client->execute(Command::of('GET', 'cart:42'));                   // 'ana'
$client->execute(Command::of('GET', 'cart:43'));                   // null
$client->execute(Command::of('BLPOP', 'jobs', 30));                // waits up to 30 s
$client->execute(Command::of('GET', 'cart:42'), Deadline::in(50)); // or fails within 50 ms
$client->execute(Command::of('SET', 'cart:42:seen', 1), idempotent: Idempotent::Yes); // again after a lost reply

$client->pipeline(Command::of('INCR', 'hits'), Command::of('GET', 'cart:42'))->values(); // [1, 'ana']: one round trip
do {                                                                 // optimistic locking
    $result = $client->transaction(
        fn(): array => [Command::of('SET', 'stock:7', (int) $client->get('stock:7') - 1)],
        watch: ['stock:7'],
    );
} while ($result->isAborted());
$client->runScript(Script::of('return redis.call("GET", KEYS[1])'), keys: ['cart:42']); // EVALSHA, EVAL once
```

Under Sentinel, the endpoint is the service, and everything else applies
to its primary (SPEC-001 §7.2, §10.2):

```php
// illustrative: it needs a Sentinel group
use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\ValueObject\Credentials;
use KaririCode\Redis\ValueObject\Endpoint;

// The userinfo is the primary's; the Sentinels' credentials are parameters.
$client = Client::fromDsn('redis+sentinel://app:' . rawurlencode($secret) . '@10.0.0.1,10.0.0.2,10.0.0.3/cache/1'
    . '?sentinel_username=watcher&sentinel_password=' . rawurlencode($sentinelSecret));

$client = new Client(new ClientConfig(
    endpoint: new SentinelService(
        name: 'cache',
        sentinels: [Endpoint::tcp('10.0.0.1', 26379), Endpoint::tcp('10.0.0.2', 26379), Endpoint::tcp('10.0.0.3', 26379)],
        credentials: new Credentials('watcher', $sentinelSecret),
    ),
    database: 1,
    credentials: new Credentials('app', $secret),
));
$client->set('cart:42', 'ana'); // on the primary the Sentinels name, again after a failover
```


## Protocol

`Parser` reads what a connection receives: `feed()` appends bytes in
order, and `next()` returns the next complete `Frame`, or null while the
bytes end inside one. It never reads a socket (ADR-003). Values follow the
reply model of SPEC-001 §4.4: numbers are `int`, doubles `float` (`INF`,
`NAN` included), maps `Reply\Map` with keys of any type in the server's
order, big numbers `Reply\BigNumber`, errors inside aggregates
`Reply\ErrorReply`.

Every frame is checked against the grammar, and a malformed one raises
`MalformedFrameException` (RD_4650), whose `offset` is where the frame
starts in the stream; the connection that owns the parser is then
discarded (ADR-008). Every header
is checked against a limit before its payload is buffered (RD_4651):

| Limit | Default | `ParserLimits` argument |
| --- | --- | --- |
| bulk string, verbatim string, blob error, streamed string total | 512 MB | `bulkBytes` |
| simple string, error, number, double and big number line | 64 KB | `lineBytes` |
| aggregate elements (map pairs count twice) | 16,777,216 | `aggregateElements` |
| nesting depth | 64 | `depth` |

`Encoder` writes `Command` values: the name is checked (letters, digits,
dots, underscores and hyphens, starting with a letter), every argument is a
bulk string, so a value with CRLF in it stays a value (ADR-005).

## Command catalog

`CommandCatalog` describes each command and subcommand as the official
metadata does (`src/commands/*.json` of Redis 8.12.2 and Valkey 9.2.2):
arity, flags, key specifications, the `request_policy` and
`response_policy` tips, nondeterministic output, the first version and the
deprecation. The families differ (65 commands only in Redis, 36 only in
Valkey, and options such as `SET IFEQ`), so each has its own table.

The table is generated: `tools/catalog/fetch.sh` checks out the pinned tags
and `composer catalog` regenerates `src/Core/Catalog/Generated/CommandTable.php`,
recording the commit and a SHA-256 of the files it read. Only functional
facts are committed, never the text of the sources (ADR-006). The
conformance suite fails when the committed table differs from what the
pinned sources give, and the integration suite compares it with the
`COMMAND` reply of the pinned servers.

## Keys and slots

`KeyExtractor` finds the keys of a call the way `getKeysFromCommandWithSpecs()`
in the server does: from the key specifications (`index` and `keyword`
begin searches, `range` and `keynum` find rules), and from native
extractors for `SORT`, `SORT_RO`, `MIGRATE`, `XREAD`, `XREADGROUP`,
`GEORADIUS`, `GEORADIUSBYMEMBER` and Valkey's conditional `EXEC`, whose
specifications the server marks incomplete or unknown. A specification that
does not fit the call drops every key, as in the server. `KeyPositions`
keeps the keys, the `NOT_KEY` arguments that only decide the slot (the
shard channel of `SPUBLISH`) and the `SORT` patterns apart.

`HashSlot::of()` gives the slot of a key, 0 to 16383: CRC16 XMODEM of the
key or of its hash tag, the part between the first `{` and the next `}` when
that part is not empty.

## Limits

- The client runs one server or the primary of a Sentinel service: the
  cluster is a later milestone (SPEC-001 §18). Typed methods cover the
  string, key, hash, list, set and sorted-set families and the server
  basics; `execute()` takes any other command, streams, the set operations
  and lexical ranges of sorted sets included.
- Under Sentinel, every command goes to the primary: replicas and read
  preference arrive with the cluster (M4). A client finds a new primary when
  its connection fails or closes, or on `READONLY`, `LOADING` or
  `MASTERDOWN`; the `+switch-master` listener that tells a worker sooner
  arrives with the subscriber (M5). Until the Sentinels demote an old
  primary that stays up, about 8 s after the failover, a connection to it
  still writes there, as with every Sentinel client.
- Each new client asks the Sentinels on its first call, so a PHP-FPM
  request pays that round trip; a persistent client keeps the socket to a
  primary that moved until its worker ends. The TLS options apply to the
  Sentinels and to the primary alike.
- A connection that went half-open, its peer gone without closing it, is
  found only when its next read times out (SPEC-001 §6.6).
- `EXPIRE`'s conditions (`ExpireCondition`) and `EXPIRETIME` need Redis 7.0
  or Valkey 7.2; Redis 6.2 refuses them with its own error. A hash field's
  own expiry needs Redis 7.4 or Valkey 9.0, and `HGETEX` and `HSETEX` Redis
  8.0 or Valkey 9.0, `HGETDEL` Redis 8.0 or Valkey 9.1. `HSETEX`'s key
  condition (`NX`, `XX`), which only Valkey takes, goes through
  `execute()`. `LMPOP` and `BLMPOP` need Redis 7.0 or Valkey 7.2.
- A name lookup runs in the system resolver, whose own timeouts apply: the
  connect budget counts its time but cannot cut it short.
- A persistent client on a server without `RESET` (before 6.2) closes its
  socket after each exchange, so a transaction with `WATCH` always reads as
  aborted there; use a client that is not persistent for it.
- A script's reply keeps the key prefix on any key it returns.
- Two clients of the same configuration in one process share its persistent
  socket, as PHP shares persistent streams by key: `close()` on one closes
  the other's, whose next call opens a new one, and a `MULTI` or `WATCH` one
  leaves open is reset when the other opens. Give each a client name of its
  own (SPEC-001 §19).
- A persistent client registers a shutdown function, which PHP keeps until
  the process ends: in a long-running worker, keep one client per
  configuration rather than one per job.
- Under a key prefix, a command the catalog does not know (a module's, or a
  newer server's) needs its keys marked with `Key` (SPEC-001 §13.6).
- A process created by `fork()` that inherits a TLS connection sends the TLS
  close alert on the shared socket when PHP frees it, which ends the
  parent's session: connect after forking (SPEC-001 §19).
- The catalog describes the pinned versions. A command a newer server adds
  is unknown until the table is regenerated; a module command is unknown
  too, and its keys must be marked with `Key` (ADR-006).
- Key extraction matches the server for every call the server accepts. For
  calls it refuses, the server sometimes reads a key count leniently
  (`atoi`) where this package reads none; the server refuses those calls
  anyway (SPEC-001 §5.3).
- The parser accepts streamed aggregates only for arrays, sets and maps, as
  RESP3 defines them; no server sends streamed replies today.

## Architecture

The core is pure PHP and sans-I/O (ADR-002, ADR-003): the protocol, the
catalog and key extraction compute, and only a transport touches a socket.
The layers and the namespace of each part are in SPEC-001 §3.

| Layer | Namespace | M1 | M2 | M3 |
| --- | --- | --- | --- | --- |
| Values | `ValueObject`, `Enum`, `Configuration`, `Command` | `Command`, `Key`, `Frame`, replies, specifications, `ParserLimits` | `ClientConfig`, `Dsn`, `TlsOptions`, `Endpoint`, `Deadline`, `ServerInfo`, the results of typed commands and batches, command options | `SentinelService`, the Sentinel DSN |
| Protocol | `Core\Protocol` | `Encoder`, `Parser` | | |
| Catalog | `Core\Catalog` | `CommandCatalog`, `KeyExtractor`, `HashSlot` | `BlockTime` | |
| Connection | `Core\Connection` | | `Connection`, `Handshake`, `StreamTransport`, `RecordedTransport`, `ShutdownGuard` | `ROLE` in the handshake, the idle look |
| Routing | `Core\Routing` | | | `Router`, `StandaloneRouter`, `SentinelRouter` |
| Execution | `KaririCode\Redis`, `Contract`, `Core\Command`, `Core\Execution` | | `Client`, the typed command families, `ReplyShape`, `DefaultRetryPolicy`, `KeyPrefix`, `Script` | the client asks its router before each attempt |
| Errors | `Exception` | `RedisCode` and the classes of the protocol's failures | the classes of connection, server and argument failures; 50 final classes in all, one per failure (ADR-027) | RD_4730, RD_4731 and RD_4732; 53 final classes |

## Ecosystem

The client is meant to sit under the KaririCode packages that store data in
Redis today through kariricode/nosql's connection: cache, queue,
rate-limiter, circuit-breaker, tenancy and observability. ADR-024 lists each
interface point and the pull requests those packages will need; they come
after 1.0.

## Errors

Every exception implements `KaririCode\Redis\Exception\RedisException`,
carries a `RedisCode` from block RD 4600–4799, and extends a
kariricode/exception base, so callers can catch a kariricode/contract family
(SPEC-001 §9). There is one final class per failure, as kariricode/exception
sets: its named constructors state the rule that was broken, never the
rejected value, and keep the data of the failure in typed properties.

The family is the answer an edge of your application gives (Specification
ADR-001), and none is a fault of your application's caller: Runtime when a
later call may succeed, DeadlineExceeded when a time budget ran out,
Configuration when only a change of configuration or of the calling code
fixes it (ADR-027). An edge answers each with its generic text and a
correlation ID, and the message stays in your logs.

| Exception | Family | Code | Data |
| --- | --- | --- | --- |
| `MalformedFrameException` | Runtime | RD_4650 | `offset` |
| `ReplyLimitExceededException` | Runtime | RD_4651 | `maximum` |
| `ArgumentRefusedException` | Configuration | RD_4760 | |
| `InvalidCommandNameException` | Configuration | RD_4761 | |
| `InvalidOptionException` | Configuration | RD_4603 | |
| `MalformedDsnException` | Configuration | RD_4600 | |
| `UnsupportedSchemeException` | Configuration | RD_4601 | |
| `UnknownParameterException` | Configuration | RD_4602 | |
| `ConflictingOptionsException` | Configuration | RD_4604 | |
| `TlsUnavailableException` | Configuration | RD_4605 | |
| `InvalidPrefixException` | Configuration | RD_4606 | |
| `SentinelUnreachableException` | Runtime | RD_4730 | `diagnostics`: the service and how the last Sentinel failed |
| `SentinelMasterUnknownException` | Configuration | RD_4731 | |
| `RoleMismatchException` | Runtime | RD_4732 | `diagnostics`: the node and the role it answered |

The full table of codes, with the milestone that raises each, is SPEC-001
§9.1.

## Conformance

KaririCode Specification 4.8.1, ARFA 1.3 level 1 and OWASP ASVS 5.0 level 2,
as `extra.kariricode` in `composer.json` declares. The conformance suite
checks the rules it can measure (`tests/Conformance`),
[SECURITY.md](SECURITY.md) maps the ASVS requirements to tests, and the
[current candidate quality record (QD-V4103)](docs/quality/QD-V4103-COMPLIANCE.md) states the outstanding admission evidence and the applicable current specification. The historical measured quality records are [QD-V480-COMPLIANCE](docs/quality/QD-V480-COMPLIANCE.md) for milestone M3 and [QD-V462-COMPLIANCE](docs/quality/QD-V462-COMPLIANCE.md) for M1. Historical passes do not admit this revision.

## Compatibility

This development candidate has 143 public types marked `@api` and 23 implementation types marked `@internal`. No `@experimental` type is declared. Before 1.0.0 nothing is promised. From 1.0.0, a minor or patch release keeps every `@api` type and its behaviour; `@experimental` and `@internal` types may change in any release. Message texts, performance and the generated table's layout are not covered (ADR-025, Spec §32.3). The annotations describe the intended compatibility boundary, not release admission.

## Development

The tools come from [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit)
(`kcode`), which installs the toolchain pinned in `devkit.php`.

| Script | Runs |
| --- | --- |
| `composer check` | style, PHPStan, Psalm, complexity, the suites, mutation testing |
| `composer test` | the unit, integration and conformance suites |
| `composer test-integration` | the suite against the servers `REDIS_ENDPOINT` and `VALKEY_ENDPOINT` name |
| `composer catalog` | the catalog, from the checkouts `tools/catalog/fetch.sh` makes |
| `composer security` | manifest validation, audit of both locks, secret scan |
| `composer perf-audit` | the loops whose cost grows with the square of their array (Spec §13.3) |
| `composer perf-cachegrind` | the instruction lanes under Valgrind, against `tools/quality/devkit-instructions.json` (ADR-028) |
| `composer sbom` | a CycloneDX 1.5 document |

## Documentation

[`docs/`](docs/README.md) holds the client specification and the decision
records.

## Security

Report vulnerabilities privately, as [SECURITY.md](SECURITY.md) describes.
The threat model and the controls of each layer are there too.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Ask in the
[issues](https://github.com/KaririCode-PHP/redis/issues); a pull request is
merged when `composer check` passes.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework
