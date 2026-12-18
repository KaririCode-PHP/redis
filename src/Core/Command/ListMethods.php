<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Command;

use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\ListMove;
use KaririCode\Redis\Contract\ListCommands;
use KaririCode\Redis\Enum\ListEnd;
use KaririCode\Redis\Enum\Placement;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\ListPop;

/**
 * The list family of `ListCommands`, as `Client` runs it: each method
 * builds its command, runs it through `execute()`, with the deadline its
 * `Block` asks for when it blocks, and reads the reply's one documented
 * shape with `ReplyShape`.
 *
 * Preconditions: the using class runs commands through its `execute()`
 * and reads replies with its `ReplyShape` `$shape`.
 *
 * Thread-safety: as the using client's.
 *
 * Side effects: network I/O; a blocking command holds the connection
 * while it waits.
 *
 * Example:
 *     $client->rpush('jobs', 'job:7');                  // 1
 *     $client->lmpop(['jobs'], ListEnd::Left, 10);      // ListPop('jobs', ['job:7'])
 *
 * References: ADR-009; ADR-014; ADR-015; ADR-026; SPEC-001 §6.3, §8.1;
 * ListCommands.
 *
 * @internal
 *
 * @phpstan-require-implements ListCommands
 */
trait ListMethods
{
    #[\Override]
    public function lpush(string $key, string $element, string ...$elements): int
    {
        return $this->pushed(Command::of('LPUSH', $key, $element, ...$elements));
    }

    #[\Override]
    public function rpush(string $key, string $element, string ...$elements): int
    {
        return $this->pushed(Command::of('RPUSH', $key, $element, ...$elements));
    }

    #[\Override]
    public function lpushX(string $key, string $element, string ...$elements): int
    {
        return $this->pushed(Command::of('LPUSHX', $key, $element, ...$elements));
    }

    #[\Override]
    public function rpushX(string $key, string $element, string ...$elements): int
    {
        return $this->pushed(Command::of('RPUSHX', $key, $element, ...$elements));
    }

    #[\Override]
    public function lpop(string $key): ?string
    {
        $lpop = Command::of('LPOP', $key);

        return $this->shape->nullableText($lpop, $this->execute($lpop));
    }

    #[\Override]
    public function rpop(string $key): ?string
    {
        $rpop = Command::of('RPOP', $key);

        return $this->shape->nullableText($rpop, $this->execute($rpop));
    }

    /** @return list<string> */
    #[\Override]
    public function lpopCount(string $key, int $count): array
    {
        return $this->popped(Command::of('LPOP', $key, self::atLeastOne(command: 'LPOP', count: $count)));
    }

    /** @return list<string> */
    #[\Override]
    public function rpopCount(string $key, int $count): array
    {
        return $this->popped(Command::of('RPOP', $key, self::atLeastOne(command: 'RPOP', count: $count)));
    }

    #[\Override]
    public function llen(string $key): int
    {
        $llen = Command::of('LLEN', $key);

        return $this->shape->integer($llen, $this->execute($llen));
    }

    /** @return list<string> */
    #[\Override]
    public function lrange(string $key, int $start, int $stop): array
    {
        $lrange = Command::of('LRANGE', $key, $start, $stop);

        return $this->shape->texts($lrange, $this->execute($lrange));
    }

    #[\Override]
    public function lindex(string $key, int $index): ?string
    {
        $lindex = Command::of('LINDEX', $key, $index);

        return $this->shape->nullableText($lindex, $this->execute($lindex));
    }

    #[\Override]
    public function lset(string $key, int $index, string $element): void
    {
        $lset = Command::of('LSET', $key, $index, $element);

        $this->shape->ok($lset, $this->execute($lset));
    }

    #[\Override]
    public function linsert(string $key, Placement $placement, string $pivot, string $element): ?int
    {
        $linsert = Command::of('LINSERT', $key, $placement === Placement::Before ? 'BEFORE' : 'AFTER', $pivot, $element);
        $length = $this->shape->integer($linsert, $this->execute($linsert));

        return $length === -1 ? null : $length;
    }

    #[\Override]
    public function lrem(string $key, string $element, ?int $count = null, ListEnd $from = ListEnd::Left): int
    {
        $removing = $count === null ? 0 : self::atLeastOne(command: 'LREM', count: $count);
        $lrem = Command::of('LREM', $key, $from === ListEnd::Left ? $removing : -$removing, $element);

        return $this->shape->integer($lrem, $this->execute($lrem));
    }

    #[\Override]
    public function ltrim(string $key, int $start, int $stop): void
    {
        $ltrim = Command::of('LTRIM', $key, $start, $stop);

        $this->shape->ok($ltrim, $this->execute($ltrim));
    }

    #[\Override]
    public function lpos(string $key, string $element, int $rank = 1): ?int
    {
        $lpos = Command::of('LPOS', $key, $element, 'RANK', self::notZero(command: 'LPOS', rank: $rank));

        return $this->shape->nullableInteger($lpos, $this->execute($lpos));
    }

    /** @return list<int> */
    #[\Override]
    public function lposAll(string $key, string $element, int $rank = 1): array
    {
        $lpos = Command::of('LPOS', $key, $element, 'RANK', self::notZero(command: 'LPOS', rank: $rank), 'COUNT', 0);

        return $this->shape->integers($lpos, $this->execute($lpos));
    }

    #[\Override]
    public function lmove(string $source, string $destination, ListMove $move): ?string
    {
        $lmove = Command::of('LMOVE', $source, $destination, ...$move->words());

        return $this->shape->nullableText($lmove, $this->execute($lmove));
    }

    #[\Override]
    public function blmove(string $source, string $destination, ListMove $move, Block $block): ?string
    {
        $blmove = Command::of('BLMOVE', $source, $destination, ...[...$move->words(), $block->word()]);

        return $this->shape->nullableText($blmove, $this->execute($blmove, $block->deadline()));
    }

    /** @param array<array-key, string> $keys */
    #[\Override]
    public function lmpop(array $keys, ListEnd $from, int $count = 1): ?ListPop
    {
        $lmpop = Command::of('LMPOP', ...self::multiPop(command: 'LMPOP', keys: $keys, from: $from, count: $count));

        return $this->shape->listPop($lmpop, $this->execute($lmpop));
    }

    /** @param array<array-key, string> $keys */
    #[\Override]
    public function blmpop(Block $block, array $keys, ListEnd $from, int $count = 1): ?ListPop
    {
        $blmpop = Command::of('BLMPOP', $block->word(), ...self::multiPop(command: 'BLMPOP', keys: $keys, from: $from, count: $count));

        return $this->shape->listPop($blmpop, $this->execute($blmpop, $block->deadline()));
    }

    #[\Override]
    public function blpop(Block $block, string $key, string ...$keys): ?ListPop
    {
        $blpop = Command::of('BLPOP', $key, ...[...$keys, $block->word()]);

        return $this->shape->listPop($blpop, $this->execute($blpop, $block->deadline()));
    }

    #[\Override]
    public function brpop(Block $block, string $key, string ...$keys): ?ListPop
    {
        $brpop = Command::of('BRPOP', $key, ...[...$keys, $block->word()]);

        return $this->shape->listPop($brpop, $this->execute($brpop, $block->deadline()));
    }

    /** The length a push leaves the list at. */
    private function pushed(Command $push): int
    {
        return $this->shape->integer($push, $this->execute($push));
    }

    /**
     * The elements a pop with a count took, none when the list is missing.
     *
     * @return list<string>
     */
    private function popped(Command $pop): array
    {
        return $this->shape->textsOrNone($pop, $this->execute($pop));
    }

    /**
     * The words of an `LMPOP` after its block time: the keys, the end and
     * the count.
     *
     * @param array<array-key, string> $keys
     *
     * @return list<string|int>
     *
     * @throws ArgumentRefusedException when $keys is empty or $count below 1
     */
    private static function multiPop(string $command, array $keys, ListEnd $from, int $count): array
    {
        if ($keys === []) {
            throw ArgumentRefusedException::noKey($command);
        }

        return [count($keys), ...array_values($keys), $from === ListEnd::Left ? 'LEFT' : 'RIGHT', 'COUNT', self::atLeastOne(command: $command, count: $count)];
    }

    /** @throws ArgumentRefusedException for a count below 1 */
    private static function atLeastOne(string $command, int $count): int
    {
        return $count < 1 ? throw ArgumentRefusedException::countBelowOne($command) : $count;
    }

    /** @throws ArgumentRefusedException for a rank of 0 */
    private static function notZero(string $command, int $rank): int
    {
        return $rank === 0 ? throw ArgumentRefusedException::rankZero($command) : $rank;
    }
}
