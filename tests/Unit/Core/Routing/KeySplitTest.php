<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\HashSlot;
use KaririCode\Redis\Core\Routing\KeySplit;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\CommandSpec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The split of a `multi_shard` command by the slots of its keys (ADR-011). */
#[CoversClass(KeySplit::class)]
final class KeySplitTest extends TestCase
{
    #[Test]
    public function splitsMsetWithEachValueBesideItsKey(): void
    {
        $parts = self::split(Command::of('MSET', 'a', '1', 'b', '2', 'd', '3'));

        self::assertSame([[HashSlot::of('a'), ['MSET', 'a', '1'], [0]], [HashSlot::of('b'), ['MSET', 'b', '2'], [1]], [HashSlot::of('d'), ['MSET', 'd', '3'], [2]]], $parts);
    }

    #[Test]
    public function keepsTheKeysOfOneSlotTogetherInTheirOrder(): void
    {
        $parts = self::split(Command::of('MGET', '{b}1', 'a', '{b}2'));

        self::assertSame([[HashSlot::of('b'), ['MGET', '{b}1', '{b}2'], [0, 2]], [HashSlot::of('a'), ['MGET', 'a'], [1]]], $parts);
    }

    #[Test]
    public function countsTheKeysOfEachPartAndKeepsTheWordsAfterTheLastKey(): void
    {
        $parts = self::split(Command::of('MSETEX', 2, 'a', '1', 'b', '2', 'NX', 'EX', 60));

        self::assertSame([['MSETEX', '1', 'a', '1', 'NX', 'EX', '60'], ['MSETEX', '1', 'b', '2', 'NX', 'EX', '60']], array_map(static fn(array $part): array => $part[1], $parts));
    }

    #[Test]
    public function findsNoPartsWhereTheSpecificationGivesTheKeysNoBounds(): void
    {
        self::assertNull(KeySplit::bySlot(self::spec('MSETEX'), Command::of('MSETEX', 'two', 'a', '1')), 'a count that is no number');
        self::assertNull(KeySplit::bySlot(self::spec('MSETEX'), Command::of('MSETEX', 3, 'a', '1')), 'fewer keys than counted');
        self::assertNull(KeySplit::bySlot(self::spec('PING'), Command::of('PING')), 'no key specification');
    }

    /** @return list<array{int, list<string>, list<int>}> */
    private static function split(Command $command): array
    {
        $parts = KeySplit::bySlot(self::spec($command->name), $command);
        self::assertNotNull($parts);

        return array_map(static fn(array $part): array => [$part[0], $part[1]->words(), $part[2]], $parts);
    }

    private static function spec(string $name): CommandSpec
    {
        $spec = new CommandCatalog()->find($name);
        self::assertNotNull($spec);

        return $spec;
    }
}
