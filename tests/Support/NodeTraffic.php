<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

/**
 * What one client sent each node of a real cluster or Sentinel group, so a
 * test sees where a command went, not only what came back.
 */
final class NodeTraffic
{
    /** The commands a client sends for itself: in a handshake, after an `ASK`, and to learn the topology. */
    private const array ITS_OWN = ['HELLO', 'AUTH', 'CLIENT', 'SELECT', 'READONLY', 'ROLE', 'ASKING', 'CLUSTER', 'SENTINEL'];

    /** @var list<NotedTransport> */
    private array $transports = [];

    /** A transport whose commands are noted: `new Client($config, $traffic->transport(...))`. */
    public function transport(): NotedTransport
    {
        return $this->transports[] = new NotedTransport();
    }

    /** @return list<string> the caller's commands a node was sent, a line of words each */
    public function sentTo(string $node): array
    {
        return self::callers(array_filter($this->connections(), static fn(array $connection): bool => $connection['node'] === $node));
    }

    /** @return list<string> the caller's commands sent over connections that a cluster's client opened to read from a replica */
    public function sentAfterReadonly(): array
    {
        return self::callers(array_filter($this->connections(), static fn(array $connection): bool => in_array(['READONLY'], $connection['commands'], true)));
    }

    /** @return list<array{node: string, commands: list<non-empty-list<string>>}> */
    private function connections(): array
    {
        return array_merge(...array_map(static fn(NotedTransport $transport): array => $transport->connections, $this->transports));
    }

    /**
     * @param array<int, array{node: string, commands: list<non-empty-list<string>>}> $connections
     *
     * @return list<string>
     */
    private static function callers(array $connections): array
    {
        $commands = array_merge(...array_values(array_map(static fn(array $connection): array => $connection['commands'], $connections)));

        return array_values(array_map(
            static fn(array $words): string => implode(' ', $words),
            array_filter($commands, static fn(array $words): bool => !in_array($words[0], self::ITS_OWN, true)),
        ));
    }
}
