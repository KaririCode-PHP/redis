<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Core\Routing\ClusterScan;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The cursor of a scan of the cluster: a primary, the node that gave the cursor, and that node's cursor (SPEC-001 §8.4). */
#[CoversClass(ClusterScan::class)]
final class ClusterScanTest extends TestCase
{
    #[Test]
    public function writesACursorThatNamesThePrimaryAndTheNodeThatGaveIt(): void
    {
        self::assertSame('5461-0', ClusterScan::from(5461)->text());
        self::assertSame('5461-' . hash('crc32b', '10.0.0.2:7000') . '-17', ClusterScan::at(slot: 5461, node: '10.0.0.2:7000', cursor: '17')->text());
        self::assertEquals(ClusterScan::from(5461), ClusterScan::parse('5461-0'));
        self::assertSame(5461, ClusterScan::from(5461)->slot);
    }

    /** A server's cursor is a place in its own hash table: any other node starts at 0. */
    #[Test]
    public function givesTheCursorBackOnlyToTheNodeItCameFrom(): void
    {
        $place = ClusterScan::parse(ClusterScan::at(slot: 0, node: '10.0.0.2:7000', cursor: '18446744073709551615')->text());

        self::assertSame('18446744073709551615', $place?->cursorFor('10.0.0.2:7000'), 'the largest cursor, 64 bits');
        self::assertSame('0', $place->cursorFor('10.0.0.3:7000'));
        self::assertSame('0', ClusterScan::from(0)->cursorFor('10.0.0.2:7000'));
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['0'])]
    #[TestWith(['17'])]
    #[TestWith(['5461-17'])]
    #[TestWith(['5461-0-17'])]
    #[TestWith(['5461-0000000-17'])]
    #[TestWith(['5461-0000000G-17'])]
    #[TestWith(["5461-0\n"])]
    #[TestWith(['-0'])]
    #[TestWith(['100000-0'])]
    #[TestWith(['5461-0a0b0c0d-184467440737095516150'])]
    public function readsNoOtherText(string $cursor): void
    {
        self::assertNull(ClusterScan::parse($cursor));
    }
}
