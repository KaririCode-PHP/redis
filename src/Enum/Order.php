<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * The order a range of a sorted set comes in: from the lowest score up, or
 * from the highest down (`REV`) (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Order;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "*1\r\n$3\r\nana\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client->zrange('board', 0, 9, Order::Descending) === ['ana']);
 * $expected = new Encoder()->encode(Command::of('ZRANGE', 'board', '0', '9', 'REV'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "ZRANGE" (REV); ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum Order
{
    case Ascending;
    case Descending;
}
