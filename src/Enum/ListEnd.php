<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * An end of a list: its head (`LEFT`) or its tail (`RIGHT`), where `LMOVE`,
 * `LMPOP` and `LREM` take or remove elements (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\ListEnd;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "*2\r\n$4\r\njobs\r\n*1\r\n$1\r\nx\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * $result = $client->lmpop(['jobs'], ListEnd::Right, 10);
 * assert($result?->elements === ['x']);
 * $expected = new Encoder()->encode(Command::of('LMPOP', '1', 'jobs', 'RIGHT', 'COUNT', '10'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "LMOVE", "LMPOP", "LREM"; ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum ListEnd
{
    case Left;
    case Right;
}
