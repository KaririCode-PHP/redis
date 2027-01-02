# KaririCode Redis

[![CI](https://github.com/KaririCode-PHP/redis/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/redis/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)

Redis and Valkey client for PHP 8.4, built from the official RESP specification and command metadata.

An application that keeps data in Redis has to decide what to do when a reply is
late, a connection breaks or the primary changes. This client gives each of those
cases a rule: every call has a deadline, a connection in doubt is closed, a write
that may have run is not sent again unless you allow it, and every failure has its
own exception. Use it to cache values with an expiry, keep counters and rankings,
pass jobs through a list, update several keys in one transaction, or run a Lua
script.

It is written in PHP: it needs no Redis extension and no framework, and it talks to a
Redis or Valkey server that you run: one server, a Sentinel service or a Redis
Cluster. There is no release yet; [Status](#status) says what works.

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

Not released: use the development branch to evaluate it. The commands, pipelines,
transactions and scripts of this page work against one server, a Sentinel service and
a Redis Cluster, and reads can go to replicas. Pub/Sub, a client-side cache, locks, a
streams consumer, a session handler and telemetry events are planned, in the
[milestones of SPEC-001](docs/spec/SPEC-001-redis-client.md#18-milestones). No type is
marked experimental, and [Compatibility](#compatibility) says what may change before
1.0.0.

## Overview

`Client` opens one connection at the first call and runs commands over it. Typed
methods cover the common data types and return the same PHP values whichever protocol
version the server speaks; `execute()` takes any other command. What each command
does, such as which arguments are keys and whether it only reads, comes from the
metadata that Redis and Valkey publish
([ADR-001](docs/adr/ADR-001-sources-of-truth.md)), and the client uses it for
retries, deadlines and key prefixes.

| You want to | Use | See |
|---|---|---|
| cache a value for ten minutes | `set()` with an `Expiry` | [Typed commands](#typed-commands-and-raw-execution) |
| let one field of a hash expire | `hexpire()` | [Typed commands](#typed-commands-and-raw-execution) |
| keep a counter or a ranking | `incr()`, `zadd()`, `zrangeWithScores()` | [Typed commands](#typed-commands-and-raw-execution) |
| wait for a job in a list | `blpop()` with a `Block` time | [Typed commands](#typed-commands-and-raw-execution) |
| send many commands at once | `pipeline()` | [Typed commands](#typed-commands-and-raw-execution) |
| change stock only if nobody else did | `transaction()` with `watch` | [Typed commands](#typed-commands-and-raw-execution) |
| share one database between applications or tenants | a key prefix | [Key prefix](#key-prefix) |
| go on after a primary fails | a Sentinel service | [High availability with Sentinel](#high-availability-with-sentinel) |
| spread the keys over several servers | a Redis Cluster | [Redis Cluster](#redis-cluster) |
| take reads off the primary, or keep them in one zone | `ReadPreference` | [Read from replicas](#read-from-replicas) |
| test code that uses the client, with no server | `RecordedTransport` | [Test without a server](#test-without-a-server) |

**Boundaries.** The client sends and returns strings and numbers: your application
turns objects into text and chooses key names, expiry times and the server's access
rules. For a released client that works through phpredis or Predis, and for MongoDB
and Elasticsearch, use
[`kariricode/nosql`](https://github.com/KaririCode-PHP/nosql). For jobs with attempts
and a dead-letter queue, use
[`kariricode/queue`](https://github.com/KaririCode-PHP/queue).

## Features

**Commands**

- **Data types.** Strings, keys, hashes with an expiry for each field, lists, sets,
  sorted sets and the basic server commands have typed methods. A missing value is
  `null`, and conditions and expiry times are objects, not words.
  [Typed commands](#typed-commands-and-raw-execution)
- **Any other command.** `execute()` sends it, streams, geography and modules
  included, and returns the reply in PHP values.
  [Typed commands](#typed-commands-and-raw-execution)
- **Blocking commands.** A wait has a time limit, or none when you say so; it is added
  to the deadline of the call.
  [ADR-009](docs/adr/ADR-009-deadlines-and-blocking-commands.md)
- **Batches.** A pipeline sends many commands in one round trip and keeps each
  refusal at its position. A transaction runs all its commands together, or none when
  a watched key changed. Losing the watched connection aborts the transaction.
  [Typed commands](#typed-commands-and-raw-execution)
- **Lua scripts.** The script is sent once and then called by its digest.
  [Typed commands](#typed-commands-and-raw-execution)

**Connection**

- **Where to connect.** TCP, a Unix socket or TLS, to one server, a Sentinel service
  or a Redis Cluster, from a connection string or from objects. With TLS, the
  certificate and the host name are always checked.
  [Connections, deadlines and TLS](#connections-deadlines-and-tls)
- **Protocol.** RESP3 when the server has it and RESP2 when not, or the version you
  ask for. [ADR-004](docs/adr/ADR-004-resp3-first.md)
- **Persistent connections.** Off by default. When on, a connection is reset before
  each use, and one left in the middle of an exchange is closed.
  [Connections, deadlines and TLS](#connections-deadlines-and-tls)
- **Key prefix.** Added to every key that a command names and removed from the keys
  in a reply. [Key prefix](#key-prefix)

**Failures**

- **Deadlines.** One time budget covers the connection, the handshake and the reply
  of a call, retries included.
  [Connections, deadlines and TLS](#connections-deadlines-and-tls)
- **Retries.** Three attempts by default, only for a command that did not run or that
  only reads. You can mark a write as safe to repeat, or supply another policy.
  [Retries](#retries)
- **Failover.** After a failover, a call looks for the new primary, under Sentinel and
  in a cluster. [High availability with Sentinel](#high-availability-with-sentinel)
- **Exceptions.** One class and one code for each cause, with the server, the command
  name, the attempt and whether the command may have run. Arguments are left out.
  [Errors](#errors)

**Many servers**

- **Redis Cluster.** Each command goes to the server that holds its key. A pipeline, or
  an `MGET`, `MSET` or `DEL` over many keys, is split, and its replies come back in
  your order. [Redis Cluster](#redis-cluster)
- **Reads from replicas.** Choose them for the client or for one call, and prefer the
  servers of your zone. [Read from replicas](#read-from-replicas)

**Parts to use alone**

- **Protocol reader and writer.** Encode commands and read RESP2 and RESP3 bytes from
  any source, with limits on size and depth. [Protocol](#protocol)
- **Command catalog.** Arity, flags, keys and first version of each command of Redis
  8.12.2 and Valkey 9.2.2. [Command catalog](#command-catalog)
- **Keys and cluster slots.** The keys of a call, and the slot of a key.
  [Keys and slots](#keys-and-slots)
- **Transport.** The interface that moves the bytes: PHP streams, a recorded script
  for tests, or one of yours. [Test without a server](#test-without-a-server),
  [ADR-003](docs/adr/ADR-003-sans-io-layers.md)

## Requirements

- PHP ^8.4
- [kariricode/contract](https://github.com/KaririCode-PHP/contract) ^2.16
  and [kariricode/exception](https://github.com/KaririCode-PHP/exception)
  ^3.0
- ext-openssl, suggested, for TLS connections
- A Redis or Valkey server for everything but the protocol, the catalog and the
  recorded transport. The integration suite runs on Redis 8.12.2 and Valkey 9.2.2;
  [Limits](#limits) names the commands that need a recent version.

## Installation

The package is not on Packagist yet. To evaluate the development branch, add the repository to a Composer project:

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

echo count($keys), ' keys in slot ', HashSlot::of($keys[0]), "\n";   // 2 keys in slot 10778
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

A pipeline is not a transaction: other clients can write between its commands. It
does not throw when the server refuses one of them; the refusal is an `ErrorReply` in
the result, found with `errors()` or thrown by `throwFirstError()`. A command that
fails inside a transaction does not undo the others, as in Redis itself.

### Connections, deadlines and TLS

The connection string takes these forms, where `userinfo` is a user name, a colon and
the password, each percent-encoded; a parameter it does not know is refused:

```text
redis://[userinfo@]host[:6379][/database]
rediss://...                                        the same over TLS
unix:///path/to/redis.sock?db=0
redis+sentinel://[userinfo@]host[:26379],.../service[/database]
rediss+sentinel://...                               the same over TLS
```

| Budget | Default | Covers |
|---|---|---|
| `connect_timeout` | 1,000 ms | opening the connection |
| `read_timeout` | 2,000 ms | each write and each reply; a blocking command adds its wait |
| `operation_deadline` | 5,000 ms | the whole call, with its retries. `runScript()`, when it has to send the source, and each step of a `transaction()` with `watch` start a budget of their own |

- The handshake sends the credentials, the client name and the database in one round
  trip.
- A timeout, an end of file, a reset or a malformed reply closes the connection, so a
  late reply is never read as the answer to another command. After `fork()`, the
  child opens its own connection.
- Encryption is on only with `rediss://` or `TlsOptions`; `redis://` sends the
  password as plain text. TLS takes 1.2 or later, a CA file for a private authority
  (`tls_ca_file`) and a client certificate. Its verification cannot be turned off.
- `persistent=1` keeps one socket for each server, TLS settings, user, database,
  protocol, client name and process, so two databases never exchange sockets. Each
  use starts with `RESET` and the handshake.

### Retries

The default policy makes up to three attempts, with a random wait of at most 50 ms
that doubles up to one second, and never goes past the deadline of the call.

| What happened | Runs again |
|---|---|
| the command was not sent | yes |
| the server refused it for a moment: loading, cluster down, primary down | yes |
| the reply was lost after sending | only a command that reads, or a call with `Idempotent::Yes` |
| any other refusal | no |

So a write whose reply is lost ends with an exception, and `diagnostics` says that it
may have run. The policy is the `RetryPolicy` interface of `kariricode/contract`:
pass another in `ClientConfig`.

### Key prefix

With `prefix: 'shop:'` in `ClientConfig`, `get('cart')` reads `shop:cart`. The keys
come from the command metadata, so the prefix also reaches the `KEYS` of a script and
the patterns of `SORT`. Replies that name keys, as `BLPOP`, `SCAN` and `XREAD` do,
return them without it. `SCAN` stays inside the prefix, and `FLUSHDB`, `FLUSHALL`,
`DBSIZE`, `KEYS` and `RANDOMKEY` are refused, because they would reach other keys.

### High availability with Sentinel

The endpoint is the service, and everything else applies to its primary (SPEC-001
§7.2, §10.2). The client asks the Sentinels in order, with 250 ms to connect to each,
and checks that the server they name is a primary. A refused connection, a closed
socket, or `READONLY`, `LOADING` or `MASTERDOWN` makes the next attempt ask again.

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

### Redis Cluster

Give one or more nodes of the cluster. The client asks one of them which server holds
which keys, sends each command there and follows a slot that moves (SPEC-001 §7.3):

```php
// illustrative: it needs a cluster
use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\ValueObject\Endpoint;

$client = Client::fromDsn('redis+cluster://10.0.0.1:7000,10.0.0.2:7000');
$client = new Client(new ClientConfig(new ClusterSeeds([Endpoint::tcp('10.0.0.1', 7000), Endpoint::tcp('10.0.0.2', 7000)])));

$client->mget('cart:42', 'cart:43'); // two servers, one array in the order of the keys
```

A transaction, a script and any other command that takes several keys at once need
them in one slot: give them the same hash tag, as in `{cart:42}:items` and
`{cart:42}:total`. Keys in different slots are refused before anything is sent.

A split `MSET` or `DEL` is not atomic. When one server failed after another may have
run its part, the call ends with `PartialClusterExchangeException`: the client does not
hide that a part of the write may have happened.

### Read from replicas

By default every command goes to a primary. A read preference sends the commands that
only read to a replica, in a cluster and under Sentinel
([ADR-013](docs/adr/ADR-013-read-preference-and-replicas.md)):

```php
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Enum\ReadPreference;

$config = ClientConfig::fromDsn('redis+cluster://10.0.0.1:7000?read_preference=prefer_same_zone&zone=sa-east-1a');
assert($config->readPreference === ReadPreference::PreferSameZone);
```

A replica gets a write after its primary has answered, so a read from one can miss the
latest writes, your own included. Ask the primary for those reads.

### Test without a server

`RecordedTransport` replays bytes in place of a network, through the real client:

```php
use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\ValueObject\Endpoint;

$transport = new RecordedTransport(incoming: [
    "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n",   // the replies to the handshake
    "$3\r\nana\r\n",                             // the reply to GET
]);
$client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);

assert($client->get('cart:42') === 'ana');
assert(str_ends_with($transport->written, "*2\r\n$3\r\nGET\r\n$7\r\ncart:42\r\n"));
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

- Typed methods cover the
  string, key, hash, list, set and sorted-set families and the server
  basics; `execute()` takes any other command, streams, the set operations
  and lexical ranges of sorted sets included.
- The commands that subscribe to Pub/Sub channels are refused, and so are
  `MONITOR`, `SELECT`, `AUTH` and the others that change the connection: set
  those in `ClientConfig`.
- `blpop()` and the other pops remove the element: if the worker stops before it
  ends the job, the job is lost. `blmove()` keeps a copy in a second list, which
  your code clears.
- Every call blocks the process until it ends. There is no transport for an
  event loop ([ADR-018](docs/adr/ADR-018-pubsub-pushes-and-the-async-transport.md)).
- A key prefix keeps names apart and does not control access: a script can
  still reach any key that it builds itself. Use the server's ACL rules to
  separate applications that do not trust each other.
- In a cluster there is only database 0, and `CLUSTERSCAN` and `HOTKEYS` are
  refused. A key that moves to another server during a `SCAN` may come twice
  or not at all. A client of one server that gets a redirect fails with
  `ClusterRedirectUnexpectedException`: configure the cluster.
- On Redis, a replica can answer "no such key" for a key whose slot is moving
  to another server; Valkey answers with a redirect. The client cannot tell
  that reply from a missing key.
- Under Sentinel, a client finds a new primary when
  its connection fails or closes, or on `READONLY`, `LOADING` or
  `MASTERDOWN`; the `+switch-master` listener that tells a worker sooner
  arrives with the subscriber (M5). Until the Sentinels demote an old
  primary that stays up, about 8 s after the failover, a connection to it
  still writes there.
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

| Layer | Namespace | Does |
| --- | --- | --- |
| Values | `ValueObject`, `Enum`, `Configuration`, `Command` | the command, its options, the settings, the replies and the results |
| Protocol | `Core\Protocol` | writes commands and reads replies |
| Catalog | `Core\Catalog` | describes the commands, finds keys and slots |
| Connection | `Core\Connection` | the handshake, the lifecycle, and the transports |
| Routing | `Core\Routing` | chooses the server: the one you named, or the primary of a service |
| Execution | `KaririCode\Redis`, `Contract`, `Core\Command`, `Core\Execution` | the client, the typed commands, retries, the key prefix and scripts |
| Errors | `Exception` | one final class for each failure (ADR-027) |

## Ecosystem

No KaririCode package uses this client today: nosql, cache, queue, rate-limiter,
circuit-breaker, idempotency and authenticator reach Redis through phpredis, or Predis in nosql. Adapters are planned
after 1.0; [ADR-024](docs/adr/ADR-024-ecosystem-interface-points.md) lists them. The retry policy is the interface of
[`kariricode/contract`](https://github.com/KaririCode-PHP/contract), and the
exceptions follow [`kariricode/exception`](https://github.com/KaririCode-PHP/exception).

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

The other classes name what the server or the connection did, such as
`WrongTypeException` or `ReadTimedOutException`. The full table of codes is
[SPEC-001 §9.1](docs/spec/SPEC-001-redis-client.md#91-codes).

## Conformance

This revision declares KaririCode Specification 4.11.1, ARFA 1.3 level 1 and ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`). Its quality record, written against Specification 4.11.0, is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md).

The conformance suite checks the rules it can measure (`tests/Conformance`), and
[SECURITY.md](SECURITY.md) maps the ASVS requirements to tests. The records of earlier
revisions are [QD-V480-COMPLIANCE](docs/quality/QD-V480-COMPLIANCE.md) and
[QD-V462-COMPLIANCE](docs/quality/QD-V462-COMPLIANCE.md).

## Compatibility

Before 1.0.0 nothing is promised: any release may change any type. From 1.0.0, a minor
or patch release keeps every type marked `@api` and its behaviour; types marked
`@experimental` or `@internal` may change in any release. Message texts, performance
and the layout of the generated table are not covered
([ADR-025](docs/adr/ADR-025-compatibility-tests-and-toolchain.md), Spec §32.3).

## Development

The tools come from [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit).
Install once the `kcode` release that `.github/workflows/ci.yml` pins by version and
SHA-256; `kcode init` then installs the toolchain pinned in `devkit.php`.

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
