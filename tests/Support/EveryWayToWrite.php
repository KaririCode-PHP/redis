<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Core\Execution\Script;
use KaririCode\Redis\ValueObject\Command;

/**
 * One client that writes in each way it has, with reads between the
 * writes, against real servers: a test that keeps the client's traffic
 * then tells which node took what (ADR-013).
 */
final class EveryWayToWrite
{
    /** How many times run() increments its first key, which starts at 1. */
    public const int INCREMENTS = 6;

    /**
     * Writes and reads the three keys, on any shards, and deletes them.
     *
     * @return string|null the first key's value before the end: 1 and one more for each increment, when each ran once
     */
    public static function run(Client $client, string $one, string $two, string $three): ?string
    {
        $list = $one . ':list';
        $sorted = $one . ':sorted';
        $increment = Command::of('INCR', $one);
        $read = Command::of('GET', $one);

        $client->mset([$one => '1', $two => '1', $three => '1']);
        $client->mget($one, $two, $three);
        $client->incr($one);
        $client->pipeline($read, Command::of('EXISTS', $two, $three));
        $client->pipeline($read, $increment, $read);
        $client->transaction(static fn(): array => [$read, $increment]);
        $client->transaction(static function () use ($client, $one, $increment): array {
            $client->get($one);

            return [$increment];
        }, watch: [$one]);
        $client->runScript(Script::of('return redis.call("INCR", KEYS[1])'), [$one]);
        $client->runScript(Script::readsOnly('return redis.call("GET", KEYS[1])'), [$one]);
        $client->execute(Command::of('EVAL', 'return redis.call("INCR", KEYS[1])', 1, $one));
        $client->rpush($list, 'b', 'a', 'c');
        $client->execute(Command::of('SORT_RO', $list, 'ALPHA'));
        $client->execute(Command::of('SORT', $list, 'ALPHA', 'STORE', $sorted));
        $client->blpop(Block::seconds(0.05), $list);
        $client->getEx($two, Expiry::seconds(60));
        $client->getDel($three);
        $client->touch($one, $two);
        $client->execute(Command::of('PUBLISH', 'kariricode-nobody-listens', 'x'));
        $client->execute(Command::of('SCRIPT', 'LOAD', 'return 1'));
        iterator_to_array($client->scan(match: $one . '*'));
        $value = $client->get($one);
        $client->del($one, $two, $three, $list, $sorted);

        return $value;
    }
}
