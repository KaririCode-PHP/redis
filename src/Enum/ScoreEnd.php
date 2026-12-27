<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * The end of a sorted set a pop takes from: the lowest scores (`MIN`) or
 * the highest (`MAX`) (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\ScoreEnd;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "_\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client->zmpop(['tasks'], ScoreEnd::Lowest, 5) === null);
 * $expected = new Encoder()->encode(Command::of('ZMPOP', '1', 'tasks', 'MIN', 'COUNT', '5'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "ZMPOP", "BZMPOP" (MIN, MAX); ADR-026; SPEC-001
 * §8.1.
 *
 * @api
 */
enum ScoreEnd
{
    case Lowest;
    case Highest;
}
