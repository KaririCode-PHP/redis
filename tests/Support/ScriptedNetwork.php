<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use Closure;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\ValueObject\Endpoint;

/**
 * A network of scripted nodes for the tests of the routers (SPEC-001 §16):
 * each address accepts the sockets its script lists, in order, each a
 * recorded transport, and refuses once they run out, as a node that is
 * down. `$opened` keeps the address of every socket asked for, in order.
 */
final class ScriptedNetwork
{
    /** @var list<string> the address of each socket asked for, in order */
    public private(set) array $opened = [];

    /** @param array<string, list<RecordedTransport>> $sockets the sockets each address accepts, in order */
    public function __construct(
        private array $sockets,
    ) {}

    /** @return Closure(): Transport a transport per connection, which reaches the address its open() names */
    public function transports(): Closure
    {
        return fn(): Transport => new NetworkSocket($this);
    }

    /** The next socket $endpoint accepts; null when it refuses. */
    public function accept(Endpoint $endpoint): ?RecordedTransport
    {
        $address = $endpoint->label();
        $this->opened[] = $address;
        $sockets = $this->sockets[$address] ?? [];
        $socket = array_shift($sockets);
        $this->sockets[$address] = $sockets;

        return $socket;
    }

    /** How many sockets the network has made to $address. */
    public function opensTo(string $address): int
    {
        return count(array_keys($this->opened, $address, true));
    }
}
