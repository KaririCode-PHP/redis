<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Whether a random pick of several elements may repeat one: `HRANDFIELD`,
 * `SRANDMEMBER` and `ZRANDMEMBER` take a positive count for distinct
 * elements and a negative one for picks that may repeat, which this names
 * instead of a sign (ADR-026).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Distinct;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "*3\r\n$1\r\na\r\n$1\r\na\r\n$1\r\nb\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client->hrandFields('user:7', 3, Distinct::No) === ['a', 'a', 'b']);
 * $expected = new Encoder()->encode(Command::of('HRANDFIELD', 'user:7', '-3'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "HRANDFIELD", "SRANDMEMBER", "ZRANDMEMBER";
 * ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum Distinct
{
    case Yes;
    case No;
}
