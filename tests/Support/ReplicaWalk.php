<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use Closure;
use KaririCode\Redis\Client;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\ValueObject\Command;
use Random\Randomizer;

/**
 * Clients that read and write while their servers change, in an order a
 * seed fixes (ADR-013). Three clients, whose knowledge of the servers has
 * different ages, take turns for a hundred steps; one step in ten replaces
 * the oldest, and one reply in twenty is lost. Each step reads and then
 * increments a counter, in one of the ways a client can write.
 */
final readonly class ReplicaWalk
{
    /** The counters: a key of each shard of a cluster of three. */
    public const array KEYS = [1 => 'cart:1', 2 => 'cart:3', 3 => 'cart:2'];

    /**
     * @param Closure(): Client $client makes a client of the servers
     * @param Closure(Randomizer): void $disturb changes the servers now and then: it runs before each step
     */
    public function __construct(
        private SimulatedServers $servers,
        private Closure $client,
        private Closure $disturb,
    ) {}

    /** @return array<string, int> the increments of each counter that were acknowledged */
    public function run(Randomizer $random): array
    {
        $clients = [($this->client)(), ($this->client)(), ($this->client)()];
        $counted = array_fill_keys(self::KEYS, 0);
        for ($step = 0; $step < 100; ++$step) {
            ($this->disturb)($random);
            if ($random->getInt(0, 9) === 0) {
                $clients = [$clients[1], $clients[2], ($this->client)()];
            }

            $key = self::KEYS[$random->getInt(1, 3)];
            $this->servers->loseReplyTo($random->getInt(0, 19) === 0 ? 'GET' : 'NOTHING');
            try {
                $counted[$key] += self::step($clients[$random->getInt(0, 2)], $random, $key) ? 1 : 0;
            } catch (ExchangeFailure) {
                // The nodes are away: nothing was acknowledged. RD_4762, a write for a replica, is no such failure.
            }
        }

        return $counted;
    }

    /** Reads, then increments $key; true when the increment was acknowledged. */
    private static function step(Client $client, Randomizer $random, string $key): bool
    {
        $increment = Command::of('INCR', $key);
        $read = Command::of('GET', $key);
        $way = $random->getInt(0, 3);
        if ($way === 0) {
            $client->execute(Command::of('MGET', ...self::KEYS));

            return is_int($client->execute($increment));
        }

        if ($way === 1) {
            $client->pipeline($read, Command::of('DBSIZE'));

            return is_int($client->pipeline($read, $increment, $read)->values()[1]);
        }

        $transaction = $client->transaction(static function () use ($client, $read, $increment): array {
            $client->execute($read);

            return [$increment, $read];
        }, watch: $way === 2 ? [] : [$key]);

        return $transaction->isCommitted() && is_int($transaction->replies()->values()[0]);
    }
}
