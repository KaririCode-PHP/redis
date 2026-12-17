<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\ValueObject;

use KaririCode\Redis\ValueObject\KeyPositions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Key positions as routing and the key prefix read them: sorted, without
 * duplicates, with the words that decide the slot.
 */
#[CoversClass(KeyPositions::class)]
final class KeyPositionsTest extends TestCase
{
    #[Test]
    public function sortsPositionsAndDropsDuplicates(): void
    {
        $positions = KeyPositions::of(keys: [3, 1, 3], slotOnly: [5, 4, 5], patterns: [9, 7, 9], isComplete: false);

        self::assertSame([1, 3], $positions->keys);
        self::assertSame([4, 5], $positions->slotOnly);
        self::assertSame([7, 9], $positions->patterns);
        self::assertFalse($positions->isComplete);
    }

    #[Test]
    public function readsTheKeyNamesAndTheSlotWords(): void
    {
        $argv = ['CMD', 'a', 'channel', 'b'];
        $positions = KeyPositions::of(keys: [3, 1], slotOnly: [2]);

        self::assertSame(['a', 'b'], $positions->names($argv));
        self::assertSame(['a', 'channel', 'b'], $positions->slotWords($argv));
        self::assertTrue($positions->isComplete);
        self::assertSame([], $positions->patterns);
    }

    #[Test]
    public function mergesAPositionThatIsBothKeyAndSlotWord(): void
    {
        self::assertSame(['a'], KeyPositions::of(keys: [1], slotOnly: [1])->slotWords(['CMD', 'a']));
    }

    #[Test]
    public function describesACallWithoutKeys(): void
    {
        $none = KeyPositions::none();

        self::assertTrue($none->isEmpty());
        self::assertTrue($none->isComplete);
        self::assertSame([[], [], []], [$none->keys, $none->slotOnly, $none->patterns]);
        self::assertSame([], $none->names(['PING']));
        self::assertTrue(KeyPositions::of([])->isEmpty());
        self::assertFalse(KeyPositions::of(keys: [], slotOnly: [1])->isEmpty());
        self::assertFalse(KeyPositions::of([1])->isEmpty());
        self::assertTrue(KeyPositions::of(keys: [], patterns: [2])->isEmpty());
    }
}
