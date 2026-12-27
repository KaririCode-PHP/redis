<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * How `FLUSHDB` and `FLUSHALL` free the memory of the keys they delete:
 * before replying (`SYNC`) or in the background (`ASYNC`); without either,
 * the server's `lazyfree-lazy-user-flush` decides (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Flush;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "+OK\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * // Never run this operation against a shared server.
 * $client->flushDb(Flush::Async);
 * $expected = new Encoder()->encode(Command::of('FLUSHDB', 'ASYNC'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "FLUSHDB", "FLUSHALL" (ASYNC, SYNC); ADR-026;
 * SPEC-001 §8.1.
 *
 * @api
 */
enum Flush
{
    case Sync;
    case Async;
}
