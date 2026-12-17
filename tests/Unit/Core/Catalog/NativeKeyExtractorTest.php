<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Catalog;

use KaririCode\Redis\Core\Catalog\NativeKeyExtractor;
use KaririCode\Redis\ValueObject\KeyPositions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The native extractors word by word against the server functions they
 * mirror (`sortGetKeys`, `migrateGetKeys`, `xreadGetKeys`,
 * `georadiusGetKeys` in Redis 8.12.2; `execGetKeys` in Valkey 9.2.2),
 * including the calls those functions treat as syntax errors.
 */
#[CoversClass(NativeKeyExtractor::class)]
#[CoversClass(KeyPositions::class)]
final class NativeKeyExtractorTest extends TestCase
{
    /** @return iterable<string, array{list<string>, list<int>, list<int>}> */
    public static function calls(): iterable
    {
        yield 'sort alone' => [['SORT', 'k'], [1], []];
        yield 'sort without a key' => [['SORT'], [], []];
        yield 'sort with a lower-case store' => [['sort', 'k', 'store', 'out'], [1, 3], []];
        yield 'sort store without its key' => [['SORT', 'k', 'STORE'], [1], []];
        yield 'sort limit skips two words' => [['SORT', 'k', 'LIMIT', 'STORE', 'x', 'STORE', 'y'], [1, 6], []];
        yield 'sort by and get patterns' => [['SORT', 'k', 'BY', 'w_*', 'GET', 'o_*', 'GET', '#'], [1], [3, 5]];
        yield 'sort by nosort in any case' => [['SORT', 'k', 'BY', 'NoSort'], [1], []];
        yield 'sort get without its pattern' => [['SORT', 'k', 'GET'], [1], []];
        yield 'sort of a key named STORE' => [['SORT', 'STORE', 'STORE', 'out'], [1, 3], []];
        yield 'sort pattern named STORE' => [['SORT', 'k', 'GET', 'STORE', 'STORE', 'out'], [1, 5], [3]];
        yield 'read-only sort ignores store' => [['SORT_RO', 'k', 'STORE', 'out'], [1], []];
        yield 'read-only sort keeps patterns' => [['SORT_RO', 'k', 'BY', 'w_*'], [1], [3]];
        yield 'migrate one key' => [['MIGRATE', 'h', '6379', 'k', '0', '5000'], [3], []];
        yield 'migrate one empty key without KEYS' => [['MIGRATE', 'h', '6379', '', '0', '5000', 'COPY'], [3], []];
        yield 'migrate keys' => [['MIGRATE', 'h', '6379', '', '0', '5000', 'REPLACE', 'KEYS', 'a', 'b'], [8, 9], []];
        yield 'migrate password named KEYS' => [['MIGRATE', 'h', '6379', '', '0', '5000', 'AUTH', 'KEYS', 'KEYS', 'a'], [9], []];
        yield 'migrate user and password named KEYS' => [['MIGRATE', 'h', '6379', '', '0', '5000', 'AUTH2', 'KEYS', 'KEYS', 'keys', 'a'], [10], []];
        yield 'migrate KEYS with a key in place' => [['MIGRATE', 'h', '6379', 'k', '0', '5000', 'KEYS', 'a'], [], []];
        yield 'migrate KEYS without keys' => [['MIGRATE', 'h', '6379', '', '0', '5000', 'KEYS'], [], []];
        yield 'migrate unknown option before KEYS' => [['MIGRATE', 'h', '6379', '', '0', '5000', 'NOPE', 'KEYS', 'a'], [8], []];
        yield 'migrate too short' => [['MIGRATE', 'h', '6379'], [], []];
        yield 'xread' => [['XREAD', 'STREAMS', 'a', 'b', '0', '0'], [2, 3], []];
        yield 'xread with every option' => [['xread', 'block', '0', 'count', '1', 'maxcount', '2', 'maxsize', '3', 'streams', 's', '$'], [10], []];
        yield 'xread without STREAMS' => [['XREAD', 'COUNT', '1'], [], []];
        yield 'xread with an odd remainder' => [['XREAD', 'STREAMS', 'a', 'b', '0'], [], []];
        yield 'xread without streams' => [['XREAD', 'STREAMS'], [], []];
        yield 'xread with an unknown option' => [['XREAD', 'NOPE', 'STREAMS', 'a', '0'], [], []];
        yield 'xreadgroup' => [['XREADGROUP', 'GROUP', 'g', 'c', 'COUNT', '5', 'NOACK', 'CLAIM', '100', 'STREAMS', 'a', 'b', '>', '>'], [10, 11], []];
        yield 'georadius' => [['GEORADIUS', 'g', '0', '0', '1', 'km'], [1], []];
        yield 'georadius with the last destination' => [['GEORADIUS', 'g', '0', '0', '1', 'km', 'STORE', 'a', 'storedist', 'b'], [1, 9], []];
        yield 'georadius store at the end' => [['GEORADIUS', 'g', '0', '0', '1', 'km', 'STORE'], [1], []];
        yield 'georadius store before the options' => [['GEORADIUS', 'g', '0', 'STORE', 'x', 'km'], [1], []];
        yield 'georadius with its key only' => [['GEORADIUS', 'g'], [1], []];
        yield 'georadius without a key' => [['GEORADIUS'], [], []];
        yield 'exec without conditions' => [['EXEC'], [], []];
        yield 'exec conditions' => [['EXEC', 'ifeq', 'a', 'v', 'IFNE', 'b', 'w', 'nx', 'c', 'XX', 'd'], [2, 5, 8, 10], []];
        yield 'exec value missing' => [['EXEC', 'IFEQ', 'a'], [], []];
        yield 'exec key missing' => [['EXEC', 'NX'], [], []];
        yield 'exec unknown condition drops every key' => [['EXEC', 'NX', 'a', 'NOPE', 'b'], [], []];
    }

    /**
     * @param list<string> $argv
     * @param list<int> $keys
     * @param list<int> $patterns
     */
    #[Test]
    #[DataProvider('calls')]
    public function findsTheKeysTheServerFunctionFinds(array $argv, array $keys, array $patterns): void
    {
        $positions = (new NativeKeyExtractor())->extract($argv[0], $argv);

        self::assertNotNull($positions);
        self::assertSame($keys, $positions->keys);
        self::assertSame($patterns, $positions->patterns);
        self::assertSame([], $positions->slotOnly);
        self::assertTrue($positions->isComplete);
    }

    #[Test]
    public function hasNoExtractorForOtherCommands(): void
    {
        self::assertNull((new NativeKeyExtractor())->extract('GET', ['GET', 'k']));
    }
}
