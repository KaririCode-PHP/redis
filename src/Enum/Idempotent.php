<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Whether one call may run twice without harm, as its caller declares it
 * (ADR-012). The client repeats a call whose fate is unknown (the command
 * left and no reply came) only when its command only reads, by the
 * catalog's flags, or the call says `Yes`: a `SET` of a fixed value may run
 * twice, an `INCR` may not. `No` leaves the decision to the catalog.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Idempotent;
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
 * assert($client->execute(Command::of('SET', 'flag', 'on'), idempotent: Idempotent::Yes) === 'OK');
 * $expected = new Encoder()->encode(Command::of('SET', 'flag', 'on'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: ADR-012; SPEC-001 §8.1, §8.5.
 *
 * @api
 */
enum Idempotent
{
    case Yes;
    case No;
}
