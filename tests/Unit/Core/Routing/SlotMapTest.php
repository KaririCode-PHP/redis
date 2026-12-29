<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Core\Routing\SlotMap;
use KaririCode\Redis\Core\Routing\SlotRange;
use KaririCode\Redis\ValueObject\Endpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The slot map of SPEC-001 §7.3: lookups by binary search, and `MOVED` applied to one slot. */
#[CoversClass(SlotMap::class)]
#[CoversClass(SlotRange::class)]
final class SlotMapTest extends TestCase
{
    #[Test]
    public function findsTheRangeOfEverySlotAndNoneInAGap(): void
    {
        $nodes = array_map(static fn(int $port): Endpoint => Endpoint::tcp('10.0.0.1', $port), range(7000, 7006));
        $ranges = [];
        foreach ($nodes as $index => $node) {
            $ranges[] = new SlotRange(start: $index * 2000, end: $index * 2000 + 1499, primary: $node);
        }
        shuffle($ranges);
        $map = SlotMap::of($ranges);

        foreach ($nodes as $index => $node) {
            foreach ([$index * 2000, $index * 2000 + 700, $index * 2000 + 1499] as $slot) {
                self::assertSame($node, $map->rangeOf($slot)?->primary, (string) $slot);
            }
            self::assertNull($map->rangeOf($index * 2000 + 1500), 'a gap');
            self::assertNull($map->rangeOf($index * 2000 + 1999), 'a gap');
        }
        self::assertNull($map->rangeOf(16383));
        self::assertNull(SlotMap::empty()->rangeOf(0));
        self::assertTrue(SlotMap::empty()->isEmpty());
        self::assertFalse($map->isEmpty());
    }

    #[Test]
    public function givesOneSlotToANewOwnerAndKeepsTheRestOfItsRange(): void
    {
        $old = Endpoint::tcp('10.0.0.1', 7000);
        $replica = Endpoint::tcp('10.0.0.1', 7003);
        $new = Endpoint::tcp('10.0.0.2', 7001);
        $map = SlotMap::of([new SlotRange(start: 0, end: 100, primary: $old, replicas: [$replica])]);

        $moved = $map->withOwner(50, $new);
        self::assertSame([$old, [$replica]], [$moved->rangeOf(49)?->primary, $moved->rangeOf(49)?->replicas]);
        self::assertSame([$new, []], [$moved->rangeOf(50)?->primary, $moved->rangeOf(50)?->replicas]);
        self::assertSame([$old, 51, 100], [$moved->rangeOf(51)?->primary, $moved->rangeOf(51)?->start, $moved->rangeOf(100)?->end]);
        self::assertSame([0, 49], [$moved->rangeOf(0)?->start, $moved->rangeOf(49)?->end]);
        self::assertSame($old, $map->rangeOf(50)?->primary, 'the map itself does not change');

        $first = $map->withOwner(0, $new);
        $last = $map->withOwner(100, $new);
        self::assertSame([$new, 0, 0], [$first->rangeOf(0)?->primary, $first->rangeOf(0)?->start, $first->rangeOf(0)?->end]);
        self::assertSame([$old, 1, 100], [$first->rangeOf(1)?->primary, $first->rangeOf(1)?->start, $first->rangeOf(100)?->end]);
        self::assertSame([$new, 100, 100], [$last->rangeOf(100)?->primary, $last->rangeOf(100)?->start, $last->rangeOf(100)?->end]);
        self::assertSame([$old, 0, 99], [$last->rangeOf(99)?->primary, $last->rangeOf(0)?->start, $last->rangeOf(99)?->end]);
        self::assertSame($new, $map->withOwner(500, $new)->rangeOf(500)?->primary, 'a slot nobody served');
    }

    /** A slot that moved to a shard the map knows is served by that shard's replicas too; a primary it does not know has none yet. */
    #[Test]
    public function givesASlotThatMovedTheReplicasOfItsNewShard(): void
    {
        $replica = Endpoint::tcp('10.0.1.2', 7000);
        $map = SlotMap::of([
            new SlotRange(start: 0, end: 100, primary: Endpoint::tcp('10.0.0.1', 7000), replicas: [Endpoint::tcp('10.0.1.1', 7000)]),
            new SlotRange(start: 101, end: 200, primary: Endpoint::tcp('10.0.0.2', 7000), replicas: [$replica]),
        ]);

        self::assertSame([$replica], $map->withOwner(50, Endpoint::tcp('10.0.0.2', 7000))->rangeOf(50)?->replicas);
        self::assertSame([], $map->withOwner(50, Endpoint::tcp('10.0.0.3', 7000))->rangeOf(50)?->replicas);
    }

    #[Test]
    public function keepsTheZonesTheServersTold(): void
    {
        $zones = ['10.0.0.1:7000' => 'zone-a'];
        $map = SlotMap::of([new SlotRange(start: 0, end: 100, primary: Endpoint::tcp('10.0.0.1', 7000))], $zones);

        self::assertSame([$zones, $zones], [$map->zones, $map->withOwner(50, Endpoint::tcp('10.0.0.2', 7000))->zones]);
        self::assertSame([], SlotMap::empty()->zones);
    }

    #[Test]
    public function namesEachNodeOncePrimariesFirst(): void
    {
        $first = Endpoint::tcp('10.0.0.1', 7000);
        $second = Endpoint::tcp('10.0.0.2', 7000);
        $replica = Endpoint::tcp('10.0.0.3', 7000);
        $map = SlotMap::of([
            new SlotRange(start: 200, end: 300, primary: $first, replicas: [$replica]),
            new SlotRange(start: 0, end: 99, primary: $second, replicas: [$replica]),
            new SlotRange(start: 100, end: 199, primary: $first),
        ]);

        self::assertSame([$second, $first], $map->primaries());
        self::assertSame([$second, $first, $replica], $map->nodes());
        self::assertSame([], SlotMap::empty()->nodes());
    }
}
