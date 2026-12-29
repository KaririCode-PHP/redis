<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Whether a command that writes to a key may replace one that exists
 * (`REPLACE`): `COPY` and `RESTORE` leave an existing destination alone
 * unless told `Yes` (ADR-026, which prefers a named value to a boolean
 * flag).
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Overwrite;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", ":1\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client->copy('template', 'draft:7', overwrite: Overwrite::Yes));
 * $expected = new Encoder()->encode(Command::of('COPY', 'template', 'draft:7', 'REPLACE'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "COPY" (REPLACE); ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum Overwrite
{
    case Yes;
    case No;
}
