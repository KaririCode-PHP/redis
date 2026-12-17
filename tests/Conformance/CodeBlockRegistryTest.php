<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Conformance;

use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Redis\Exception\RedisCode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * RedisCode against the ecosystem registry of record, CODE-BLOCKS.md of
 * kariricode/exception, read from the installed package (ADR-007). No other
 * package may hold the block or the prefix, and a row for this package must
 * match the block exactly; the claim is a pull request to the registry.
 */
#[CoversNothing]
final class CodeBlockRegistryTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    private const int FIRST = 4600;

    private const int LAST = 4799;

    private const string PREFIX = 'RD';

    private const string PACKAGE = 'kariricode/redis';

    #[Test]
    public function redisCodeIsAValidCodeTable(): void
    {
        $table = new ErrorCodeTable(RedisCode::class);

        self::assertSame(self::PREFIX, $table->prefix);
        self::assertSame([self::FIRST, self::LAST], [$table->block->first, $table->block->last]);
    }

    /** No other package holds the block or the prefix; a row for this package, when present, is exact. */
    #[Test]
    public function theRegistryLeavesTheBlockToThisPackage(): void
    {
        $registry = file(self::REGISTRY, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($registry);
        $rows = 0;
        $claims = 0;

        foreach ($registry as $line) {
            if (preg_match('/\A\| (\d{4})–(\d{4}) \| ([A-Z0-9—]+) \| ([^|]+?) \| (released|claimed|proposed|reserved) \|/u', $line, $row) !== 1) {
                continue;
            }

            ++$rows;
            $overlaps = (int) $row[1] <= self::LAST && (int) $row[2] >= self::FIRST;
            $ours = $row[4] === self::PACKAGE;

            if ($ours) {
                self::assertSame([(string) self::FIRST, (string) self::LAST, self::PREFIX], [$row[1], $row[2], $row[3]], $line);
                self::assertContains($row[5], ['claimed', 'released'], $line);
                ++$claims;
            }

            self::assertFalse($overlaps && !$ours, 'block taken by ' . $row[4]);
            self::assertFalse(!$ours && $row[3] === self::PREFIX, 'prefix RD taken by ' . $row[4]);
        }

        self::assertGreaterThan(30, $rows, 'the registry table was read');
        self::assertLessThanOrEqual(1, $claims, 'the registry lists the block once');
    }

    /** SPEC-001 §9.1: each code sits in the range of its kind of cause. */
    #[Test]
    public function codesFollowTheDocumentedLayout(): void
    {
        $ranges = [
            'configuration' => [4600, 4619],
            'connections' => [4620, 4649],
            'the protocol' => [4650, 4659],
            'server error replies' => [4660, 4699],
            'cluster topology' => [4700, 4729],
            'Sentinel' => [4730, 4749],
            'credentials' => [4750, 4759],
            'commands refused before sending' => [4760, 4779],
            'the higher-level modules' => [4780, 4799],
        ];

        foreach (RedisCode::cases() as $case) {
            $inRange = array_filter($ranges, static fn(array $range): bool => $case->value >= $range[0] && $case->value <= $range[1]);
            self::assertCount(1, $inRange, $case->name . ' sits in a documented range');
        }
    }
}
