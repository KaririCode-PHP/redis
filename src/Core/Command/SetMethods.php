<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Command;

use Generator;
use KaririCode\Redis\Contract\SetCommands;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;

/**
 * The set family of `SetCommands`, as `Client` runs it: each method builds
 * its command, runs it through `execute()` and reads the reply's one
 * documented shape with `ReplyShape`; `sscan()` runs one `SSCAN` per page
 * the loop asks for.
 *
 * Preconditions: the using class runs commands through its `execute()`
 * and reads replies with its `ReplyShape` `$shape`.
 *
 * Thread-safety: as the using client's.
 *
 * Side effects: network I/O.
 *
 * Example:
 *     $client->sadd('tags:7', 'php');            // 1
 *     $client->smismember('tags:7', 'php', 'go'); // [true, false]
 *
 * References: ADR-004; ADR-015; ADR-026; SPEC-001 §8.1; SetCommands.
 *
 * @internal
 *
 * @phpstan-require-implements SetCommands
 */
trait SetMethods
{
    #[\Override]
    public function sadd(string $key, string $member, string ...$members): int
    {
        return $this->counted(Command::of('SADD', $key, $member, ...$members));
    }

    #[\Override]
    public function srem(string $key, string $member, string ...$members): int
    {
        return $this->counted(Command::of('SREM', $key, $member, ...$members));
    }

    /** @return list<string> */
    #[\Override]
    public function smembers(string $key): array
    {
        return $this->members(Command::of('SMEMBERS', $key));
    }

    #[\Override]
    public function sismember(string $key, string $member): bool
    {
        $sismember = Command::of('SISMEMBER', $key, $member);

        return $this->shape->flag($sismember, $this->execute($sismember));
    }

    /** @return list<bool> */
    #[\Override]
    public function smismember(string $key, string $member, string ...$members): array
    {
        $smismember = Command::of('SMISMEMBER', $key, $member, ...$members);

        return $this->shape->flags($smismember, $this->execute($smismember));
    }

    #[\Override]
    public function scard(string $key): int
    {
        return $this->counted(Command::of('SCARD', $key));
    }

    #[\Override]
    public function spop(string $key): ?string
    {
        $spop = Command::of('SPOP', $key);

        return $this->shape->nullableText($spop, $this->execute($spop));
    }

    /** @return list<string> */
    #[\Override]
    public function spopCount(string $key, int $count): array
    {
        if ($count < 1) {
            throw ArgumentRefusedException::countBelowOne('SPOP');
        }

        return $this->members(Command::of('SPOP', $key, $count));
    }

    #[\Override]
    public function srandMember(string $key): ?string
    {
        $srandMember = Command::of('SRANDMEMBER', $key);

        return $this->shape->nullableText($srandMember, $this->execute($srandMember));
    }

    /** @return list<string> */
    #[\Override]
    public function srandMembers(string $key, int $count, Distinct $distinct = Distinct::Yes): array
    {
        if ($count < 1) {
            throw ArgumentRefusedException::countBelowOne('SRANDMEMBER');
        }

        return $this->members(Command::of('SRANDMEMBER', $key, $distinct === Distinct::Yes ? $count : -$count));
    }

    #[\Override]
    public function smove(string $source, string $destination, string $member): bool
    {
        $smove = Command::of('SMOVE', $source, $destination, $member);

        return $this->shape->flag($smove, $this->execute($smove));
    }

    /** @return list<string> */
    #[\Override]
    public function sdiff(string $key, string ...$keys): array
    {
        return $this->members(Command::of('SDIFF', $key, ...$keys));
    }

    #[\Override]
    public function sdiffStore(string $destination, string $key, string ...$keys): int
    {
        return $this->counted(Command::of('SDIFFSTORE', $destination, $key, ...$keys));
    }

    /** @return list<string> */
    #[\Override]
    public function sinter(string $key, string ...$keys): array
    {
        return $this->members(Command::of('SINTER', $key, ...$keys));
    }

    /** @param array<array-key, string> $keys */
    #[\Override]
    public function sinterCard(array $keys, int $limit = 0): int
    {
        if ($keys === []) {
            throw ArgumentRefusedException::noKey('SINTERCARD');
        }

        return $this->counted(Command::of('SINTERCARD', count($keys), ...[...array_values($keys), 'LIMIT', $limit]));
    }

    #[\Override]
    public function sinterStore(string $destination, string $key, string ...$keys): int
    {
        return $this->counted(Command::of('SINTERSTORE', $destination, $key, ...$keys));
    }

    /** @return list<string> */
    #[\Override]
    public function sunion(string $key, string ...$keys): array
    {
        return $this->members(Command::of('SUNION', $key, ...$keys));
    }

    #[\Override]
    public function sunionStore(string $destination, string $key, string ...$keys): int
    {
        return $this->counted(Command::of('SUNIONSTORE', $destination, $key, ...$keys));
    }

    /**
     * The arguments are checked here, at the call, before the first page
     * is asked for.
     *
     * @return Generator<int, string>
     */
    #[\Override]
    public function sscan(string $key, ?string $match = null, ?int $count = null): Generator
    {
        if ($count !== null && $count < 1) {
            throw ArgumentRefusedException::countBelowOne('SSCAN');
        }

        return $this->sscanned($key, [
            ...$match === null ? [] : ['MATCH', $match],
            ...$count === null ? [] : ['COUNT', $count],
        ]);
    }

    /** A count the command replies with. */
    private function counted(Command $command): int
    {
        return $this->shape->integer($command, $this->execute($command));
    }

    /**
     * The members a command replies with.
     *
     * @return list<string>
     */
    private function members(Command $command): array
    {
        return $this->shape->texts($command, $this->execute($command));
    }

    /**
     * One `SSCAN` per page, from cursor 0 until the server returns 0.
     *
     * @param list<string|int> $options
     *
     * @return Generator<int, string>
     */
    private function sscanned(string $key, array $options): Generator
    {
        $cursor = '0';
        do {
            $sscan = Command::of('SSCAN', $key, $cursor, ...$options);
            [$cursor, $members] = $this->shape->page($sscan, $this->execute($sscan));
            foreach ($members as $member) {
                yield $member;
            }
        } while ($cursor !== '0');
    }
}
