<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * What `HPERSIST` did to one hash field, without the reply's integer codes
 * (ADR-014): the field or the key does not exist, the field had no expiry,
 * or its expiry was removed.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\PersistOutcome;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "*2\r\n:1\r\n:-2\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client->hpersist('session:7', 'token', 'missing') === [PersistOutcome::Removed, PersistOutcome::Missing]);
 * $expected = new Encoder()->encode(Command::of('HPERSIST', 'session:7', 'FIELDS', '2', 'token', 'missing'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "HPERSIST" (-2, -1, 1); valkey.io "HPERSIST";
 * ADR-014; ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
enum PersistOutcome
{
    case Missing;
    case NoExpiry;
    case Removed;
}
