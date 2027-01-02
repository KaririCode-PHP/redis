<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Catalog;

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\KeyExtractor;
use KaririCode\Redis\Core\Catalog\NativeKeyExtractor;
use KaririCode\Redis\Enum\KeyFlag;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\CommandSpec;
use KaririCode\Redis\ValueObject\IndexSearch;
use KaririCode\Redis\ValueObject\KeyPositions;
use KaririCode\Redis\ValueObject\KeySpec;
use KaririCode\Redis\ValueObject\RangeKeys;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The keys of calls as `COMMAND GETKEYS` reports them for Redis 8.12.2 and
 * Valkey 9.2.2: every begin search and find rule of the key
 * specifications, the native extractors where the server marks them
 * incomplete, and what the server does when a rule does not fit the call
 * (SPEC-001 §5.3).
 */
#[CoversClass(KeyExtractor::class)]
#[CoversClass(NativeKeyExtractor::class)]
#[CoversClass(KeyPositions::class)]
final class KeyExtractorTest extends TestCase
{
    /** @return iterable<string, array{ServerFamily, list<string>, list<string>}> */
    public static function calls(): iterable
    {
        $redis = ServerFamily::Redis;
        $valkey = ServerFamily::Valkey;

        yield 'one key at an index' => [$redis, ['GET', 'a'], ['a']];
        yield 'no keys' => [$redis, ['PING'], []];
        yield 'every argument a key' => [$redis, ['DEL', 'a', 'b', 'c'], ['a', 'b', 'c']];
        yield 'keys and values alternate' => [$redis, ['MSET', 'a', '1', 'b', '2'], ['a', 'b']];
        yield 'one key and its value' => [$redis, ['MSET', 'a', '1'], ['a']];
        yield 'one key and its value in Valkey' => [$valkey, ['MSETNX', 'a', '1'], ['a']];
        yield 'keys before a timeout' => [$redis, ['BLPOP', 'a', 'b', '0'], ['a', 'b']];
        yield 'subcommand key' => [$redis, ['XINFO', 'STREAM', 's', 'FULL'], ['s']];
        yield 'options after the key' => [$redis, ['SET', 'k', 'v', 'GET', 'EX', '10'], ['k']];
        yield 'source and destination' => [$redis, ['LMOVE', 'a', 'b', 'LEFT', 'RIGHT'], ['a', 'b']];
        yield 'number of keys' => [$redis, ['EVAL', 'return 1', '2', 'k1', 'k2', 'arg'], ['k1', 'k2']];
        yield 'no keys by number' => [$redis, ['EVAL', 'return 1', '0'], []];
        yield 'number of keys after a destination' => [$redis, ['ZUNIONSTORE', 'dst', '2', 'a', 'b', 'WEIGHTS', '1', '2'], ['dst', 'a', 'b']];
        yield 'number of keys first' => [$redis, ['LMPOP', '2', 'a', 'b', 'LEFT'], ['a', 'b']];
        yield 'number of keys after a timeout' => [$redis, ['BLMPOP', '0', '2', 'a', 'b', 'LEFT'], ['a', 'b']];
        yield 'number of key and value pairs' => [$redis, ['MSETEX', '2', 'a', '1', 'b', '2', 'EX', '10'], ['a', 'b']];
        yield 'number of key and value pairs in Valkey' => [$valkey, ['MSETEX', '2', 'a', '1', 'b', '2'], ['a', 'b']];
        yield 'destination without sources' => [$redis, ['PFMERGE', 'dst'], ['dst']];
        yield 'destination without sources in Valkey' => [$valkey, ['PFMERGE', 'dst'], ['dst']];
        yield 'destination with sources' => [$redis, ['PFMERGE', 'dst', 'a', 'b'], ['dst', 'a', 'b']];
        yield 'streams after their keyword' => [$redis, ['XREAD', 'COUNT', '2', 'BLOCK', '0', 'STREAMS', 'a', 'b', '0', '0'], ['a', 'b']];
        yield 'group read' => [$redis, ['XREADGROUP', 'GROUP', 'g', 'c', 'NOACK', 'STREAMS', 's', '>'], ['s']];
        yield 'group read with claims' => [$redis, ['XREADGROUP', 'GROUP', 'g', 'c', 'CLAIM', '5000', 'STREAMS', 's', '>'], ['s']];
        yield 'group named STREAMS' => [$redis, ['XREADGROUP', 'GROUP', 'STREAMS', 'c', 'STREAMS', 's', '>'], ['s']];
        yield 'sort with a destination' => [$redis, ['SORT', 'list', 'BY', 'w_*', 'LIMIT', '0', '5', 'GET', '#', 'STORE', 'out'], ['list', 'out']];
        yield 'sort with two destinations' => [$redis, ['SORT', 'list', 'STORE', 'a', 'STORE', 'b'], ['list', 'b']];
        yield 'read-only sort' => [$redis, ['SORT_RO', 'list', 'ALPHA'], ['list']];
        yield 'one migrated key' => [$redis, ['MIGRATE', 'h', '6379', 'k', '0', '5000'], ['k']];
        yield 'migrated keys' => [$redis, ['MIGRATE', 'h', '6379', '', '0', '5000', 'COPY', 'AUTH2', 'u', 'p', 'KEYS', 'a', 'b'], ['a', 'b']];
        yield 'radius with a destination' => [$redis, ['GEORADIUS', 'g', '0', '0', '10', 'km', 'STOREDIST', 'dst'], ['g', 'dst']];
        yield 'radius by member' => [$redis, ['GEORADIUSBYMEMBER', 'g', 'm', '10', 'km', 'STORE', 'dst'], ['g', 'dst']];
        yield 'radius without a destination' => [$redis, ['GEORADIUS', 'g', '0', '0', '10', 'km', 'ASC'], ['g']];
        yield 'conditional transaction in Valkey' => [$valkey, ['EXEC', 'IFEQ', 'a', 'v', 'NX', 'b', 'XX', 'c'], ['a', 'b', 'c']];
        yield 'transaction in Redis' => [$redis, ['EXEC'], []];
        yield 'transaction without conditions in Valkey' => [$valkey, ['EXEC'], []];
    }

    /**
     * @param list<string> $argv
     * @param list<string> $keys
     */
    #[Test]
    #[DataProvider('calls')]
    public function findsTheKeysTheServerFinds(ServerFamily $family, array $argv, array $keys): void
    {
        $spec = (new CommandCatalog())->resolve($argv, $family);
        self::assertNotNull($spec);

        $positions = (new KeyExtractor())->extract($spec, $argv);

        self::assertSame($keys, $positions->names($argv));
        self::assertTrue($positions->isComplete);
        self::assertSame([], $positions->slotOnly);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function invalidCalls(): iterable
    {
        yield 'key count that is not canonical' => [['EVAL', 'return 1', '01', 'k']];
        yield 'negative key count' => [['EVAL', 'return 1', '-1', 'k']];
        yield 'key count past the arguments' => [['EVAL', 'return 1', '3', 'k']];
        yield 'source count of zero drops the destination too' => [['ZUNIONSTORE', 'dst', '0']];
        yield 'pairs past the arguments' => [['MSETEX', '2', 'a', '1']];
    }

    /**
     * As in the server, a key specification that does not fit the call drops every key.
     *
     * @param list<string> $argv
     */
    #[Test]
    #[DataProvider('invalidCalls')]
    public function reportsNoKeysWhenARuleDoesNotFitTheCall(array $argv): void
    {
        $spec = (new CommandCatalog())->resolve($argv);
        self::assertNotNull($spec);

        $positions = (new KeyExtractor())->extract($spec, $argv);

        self::assertSame([], $positions->keys);
        self::assertTrue($positions->isEmpty());
        self::assertTrue($positions->isComplete);
    }

    /** The shard channel of `SPUBLISH` decides the slot without being a key (`NOT_KEY`). */
    #[Test]
    public function keepsNotKeyArgumentsForTheSlotOnly(): void
    {
        $argv = ['SPUBLISH', 'orders', 'payload'];
        $positions = (new KeyExtractor())->extract((new CommandCatalog())->find('SPUBLISH') ?? self::fail(), $argv);

        self::assertSame([], $positions->keys);
        self::assertSame([1], $positions->slotOnly);
        self::assertSame(['orders'], $positions->slotWords($argv));
        self::assertFalse($positions->isEmpty());
    }

    #[Test]
    public function keepsNoSlotWordForAnEmptyShardUnsubscribe(): void
    {
        $spec = (new CommandCatalog())->find('SUNSUBSCRIBE');
        self::assertNotNull($spec);
        $argv = ['SUNSUBSCRIBE', 'a', 'b'];

        self::assertTrue((new KeyExtractor())->extract($spec, ['SUNSUBSCRIBE'])->isEmpty());
        self::assertSame(['a', 'b'], (new KeyExtractor())->extract($spec, $argv)->slotWords($argv));
    }

    /** Every `NOT_KEY` rule adds its slot words, and the rules after it still count. */
    #[Test]
    public function readsEveryRuleAfterANotKeyRule(): void
    {
        $channel = new KeySpec(flags: [KeyFlag::NotKey], beginSearch: new IndexSearch(1), findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0));
        $second = new KeySpec(flags: [KeyFlag::NotKey], beginSearch: new IndexSearch(2), findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0));
        $key = new KeySpec(flags: [KeyFlag::ReadWrite], beginSearch: new IndexSearch(3), findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0));
        $spec = (new CommandCatalog())->find('GET');
        self::assertNotNull($spec);
        $argv = ['MODULE.CMD', 'a', 'b', 'c'];

        $positions = (new KeyExtractor())->extract(self::renamed($spec, 'MODULE.CMD', [$channel, $second, $key]), $argv);

        self::assertSame([1, 2], $positions->slotOnly);
        self::assertSame(['c'], $positions->names($argv));
    }

    #[Test]
    public function reportsSortPatternsApartFromKeys(): void
    {
        $argv = ['SORT', 'list', 'BY', 'weight_*', 'GET', '#', 'GET', 'object_*', 'BY', 'nosort'];
        $positions = (new KeyExtractor())->extract((new CommandCatalog())->find('SORT') ?? self::fail(), $argv);

        self::assertSame([1], $positions->keys);
        self::assertSame([3, 7], $positions->patterns);
    }

    /** A partial rule without a native extractor keeps what it finds and says it may miss keys. */
    #[Test]
    public function marksPartialKeysWhenNoNativeExtractorExists(): void
    {
        $spec = (new CommandCatalog())->find('XREAD') ?? self::fail();
        $renamed = new CommandSpec(
            name: 'MODULE.XREAD',
            family: $spec->family,
            arity: $spec->arity,
            flags: $spec->flags,
            keySpecs: $spec->keySpecs,
            requestPolicy: null,
            responsePolicy: null,
            nondeterministicOutput: false,
            nondeterministicOutputOrder: false,
            since: '1.0.0',
            group: 'module',
            isContainer: false,
            deprecatedSince: null,
        );
        $argv = ['MODULE.XREAD', 'STREAMS', 'a', 'b', '0', '0'];

        $positions = (new KeyExtractor())->extract($renamed, $argv);

        self::assertSame(['a', 'b'], $positions->names($argv));
        self::assertFalse($positions->isComplete);
    }

    #[Test]
    public function marksNoKeysAsPartialForAnUnknownRuleWithoutANativeExtractor(): void
    {
        $exec = (new CommandCatalog())->find('EXEC', ServerFamily::Valkey) ?? self::fail();
        $renamed = new CommandSpec(
            name: 'MODULE.EXEC',
            family: $exec->family,
            arity: $exec->arity,
            flags: $exec->flags,
            keySpecs: $exec->keySpecs,
            requestPolicy: null,
            responsePolicy: null,
            nondeterministicOutput: false,
            nondeterministicOutputOrder: false,
            since: '1.0.0',
            group: 'module',
            isContainer: false,
            deprecatedSince: null,
        );

        $positions = (new KeyExtractor())->extract($renamed, ['MODULE.EXEC', 'NX', 'a']);

        self::assertSame([], $positions->keys);
        self::assertFalse($positions->isComplete);
    }

    /** @param list<KeySpec> $keySpecs */
    private static function renamed(CommandSpec $spec, string $name, array $keySpecs): CommandSpec
    {
        return new CommandSpec(
            name: $name,
            family: $spec->family,
            arity: $spec->arity,
            flags: $spec->flags,
            keySpecs: $keySpecs,
            requestPolicy: null,
            responsePolicy: null,
            nondeterministicOutput: false,
            nondeterministicOutputOrder: false,
            since: '1.0.0',
            group: 'module',
            isContainer: false,
            deprecatedSince: null,
        );
    }
}
