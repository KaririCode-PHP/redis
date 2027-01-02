<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\ValueObject;

use KaririCode\Redis\Enum\KeyFlag;
use KaririCode\Redis\ValueObject\IndexSearch;
use KaririCode\Redis\ValueObject\KeyBounds;
use KaririCode\Redis\ValueObject\KeyNumKeys;
use KaririCode\Redis\ValueObject\KeySpec;
use KaririCode\Redis\ValueObject\KeywordSearch;
use KaririCode\Redis\ValueObject\RangeKeys;
use KaririCode\Redis\ValueObject\UnknownKeys;
use KaririCode\Redis\ValueObject\UnknownSearch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Each begin search and find rule of the key specifications, with the
 * bounds `getKeysUsingKeySpecs()` in the server checks: the end the keyword
 * search excludes, the step of `keynum`, the limit of `range`, and the
 * spans the arguments cannot hold.
 */
#[CoversClass(KeySpec::class)]
#[CoversClass(IndexSearch::class)]
#[CoversClass(KeywordSearch::class)]
#[CoversClass(UnknownSearch::class)]
#[CoversClass(RangeKeys::class)]
#[CoversClass(KeyNumKeys::class)]
#[CoversClass(UnknownKeys::class)]
#[CoversClass(KeyBounds::class)]
final class KeySpecTest extends TestCase
{
    #[Test]
    public function startsAtAConstantIndexInsideTheArguments(): void
    {
        $search = new IndexSearch(2);

        self::assertSame(2, $search->start(['XINFO', 'STREAM', 's']));
        self::assertNull($search->start(['XINFO', 'STREAM']));
        self::assertTrue($search->isKnown());
    }

    /** @return iterable<string, array{string, int, list<string>, int|null}> */
    public static function keywordSearches(): iterable
    {
        yield 'forwards' => ['STREAMS', 1, ['XREAD', 'COUNT', '1', 'STREAMS', 's', '0'], 4];
        yield 'forwards in any case' => ['STREAMS', 1, ['XREAD', 'streams', 's', '0'], 2];
        yield 'forwards from a later index' => ['STORE', 3, ['CMD', 'STORE', 'x', 'y', 'STORE', 'z'], 5];
        yield 'forwards never reads the last argument' => ['STREAMS', 1, ['XREAD', 'COUNT', 'STREAMS'], null];
        yield 'forwards absent' => ['STREAMS', 1, ['XREAD', 'COUNT', '1'], null];
        yield 'backwards from the penultimate' => ['KEYS', -2, ['MIGRATE', 'h', 'p', '', '0', '9', 'KEYS', 'a', 'b'], 7];
        yield 'backwards finds the last occurrence' => ['KEYS', -2, ['MIGRATE', 'KEYS', 'x', 'KEYS', 'a'], 4];
        yield 'backwards stops before index 1' => ['KEYS', -2, ['MIGRATE', 'KEYS', 'a'], null];
        yield 'backwards from past the start' => ['KEYS', -9, ['MIGRATE', 'KEYS', 'a'], null];
        yield 'forwards from past the end' => ['KEYS', 9, ['MIGRATE', 'KEYS', 'a'], null];
        yield 'nothing to search' => ['KEYS', 1, ['MIGRATE'], null];
    }

    /** @param list<string> $argv */
    #[Test]
    #[DataProvider('keywordSearches')]
    public function searchesTheKeywordAsTheServerDoes(string $keyword, int $startFrom, array $argv, ?int $first): void
    {
        $search = new KeywordSearch($keyword, $startFrom);

        self::assertSame($first, $search->start($argv));
        self::assertTrue($search->isKnown());
    }

    #[Test]
    public function endsARangeAtItsLastKey(): void
    {
        $argv = ['MSET', 'a', '1', 'b', '2', 'c', '3'];

        self::assertSame([1], (new RangeKeys(lastKey: 0, step: 1, limit: 0))->bounds($argv, 1)->positions());
        self::assertSame([1, 2], (new RangeKeys(lastKey: 1, step: 1, limit: 0))->bounds($argv, 1)->positions());
        self::assertSame([1, 3, 5], (new RangeKeys(lastKey: -1, step: 2, limit: 0))->bounds($argv, 1)->positions());
        self::assertSame([1, 2, 3, 4], (new RangeKeys(lastKey: -3, step: 1, limit: 0))->bounds($argv, 1)->positions());
        self::assertTrue((new RangeKeys(lastKey: 0, step: 1, limit: 0))->isKnown());
    }

    /** `XREAD ... STREAMS a b c 0 0 0`: a limit of 2 keeps the first half of what follows. */
    #[Test]
    public function dividesTheRemainingArgumentsByTheLimit(): void
    {
        $argv = ['XREAD', 'STREAMS', 'a', 'b', 'c', '0', '0', '0'];
        $bounds = (new RangeKeys(lastKey: -1, step: 1, limit: 2))->bounds($argv, 2);

        self::assertEquals(new KeyBounds(first: 2, last: 4, step: 1), $bounds);
        self::assertSame([2, 3, 4], $bounds->positions());
        self::assertSame([2, 3], (new RangeKeys(lastKey: -1, step: 1, limit: 3))->bounds($argv, 2)->positions());
    }

    /** @return iterable<string, array{KeyNumKeys, list<string>, int, list<int>|null}> */
    public static function keyCounts(): iterable
    {
        $eval = new KeyNumKeys(keyNumIndex: 0, firstKey: 1, step: 1);
        $pairs = new KeyNumKeys(keyNumIndex: 0, firstKey: 1, step: 2);

        yield 'two keys' => [$eval, ['EVAL', 's', '2', 'a', 'b', 'x'], 2, [3, 4]];
        yield 'keys up to the last argument' => [$eval, ['EVAL', 's', '2', 'a', 'b'], 2, [3, 4]];
        yield 'zero keys' => [$eval, ['EVAL', 's', '0'], 2, null];
        yield 'more keys than arguments' => [$eval, ['EVAL', 's', '3', 'a', 'b'], 2, null];
        yield 'count with a leading zero' => [$eval, ['EVAL', 's', '01', 'a'], 2, null];
        yield 'count with a plus sign' => [$eval, ['EVAL', 's', '+1', 'a'], 2, null];
        yield 'negative count' => [$eval, ['EVAL', 's', '-1', 'a'], 2, null];
        yield 'count that is a word' => [$eval, ['EVAL', 's', 'one', 'a'], 2, null];
        yield 'count past the arguments' => [$eval, ['EVAL', 's'], 2, null];
        yield 'pairs' => [$pairs, ['MSETEX', '2', 'a', '1', 'b', '2'], 1, [2, 4]];
        yield 'pairs whose last value is missing' => [$pairs, ['MSETEX', '2', 'a', '1', 'b'], 1, [2, 4]];
        yield 'pairs whose last key is missing' => [$pairs, ['MSETEX', '2', 'a', '1'], 1, null];
        yield 'count after a timeout' => [new KeyNumKeys(keyNumIndex: 1, firstKey: 2, step: 1), ['BLMPOP', '0', '2', 'a', 'b', 'LEFT'], 1, [3, 4]];
        yield 'step of zero' => [new KeyNumKeys(keyNumIndex: 0, firstKey: 1, step: 0), ['EVAL', 's', '1', 'a'], 2, null];
        yield 'first key at the command name, as the server allows' => [new KeyNumKeys(keyNumIndex: 0, firstKey: -1, step: 1), ['CMD', '1'], 1, [0]];
        yield 'key count past 64 bits of positions' => [$eval, ['EVAL', 's', '9223372036854775807', 'a'], 2, null];
        yield 'keys before the count' => [new KeyNumKeys(keyNumIndex: 0, firstKey: -9, step: 1), ['EVAL', 's', '1', 'a'], 2, null];
    }

    /**
     * @param list<string> $argv
     * @param list<int>|null $positions
     */
    #[Test]
    #[DataProvider('keyCounts')]
    public function readsTheNumberOfKeysFromItsArgument(KeyNumKeys $rule, array $argv, int $first, ?array $positions): void
    {
        $bounds = $rule->bounds($argv, $first);
        $fits = $bounds !== null && $bounds->fits(count($argv));

        self::assertSame($positions, $fits ? $bounds->positions() : null);
        self::assertTrue($rule->isKnown());
    }

    /**
     * The last argument of a span is a key only when a whole number of
     * steps reaches it, as the value of the one key of `MSET key value` is not.
     *
     * @param list<int> $positions
     */
    #[Test]
    #[TestWith([1, 1, 2, [1]])]
    #[TestWith([1, 2, 2, [1]])]
    #[TestWith([1, 3, 2, [1, 3]])]
    #[TestWith([1, 4, 2, [1, 3]])]
    #[TestWith([1, 3, 3, [1]])]
    #[TestWith([1, 4, 3, [1, 4]])]
    #[TestWith([2, 4, 1, [2, 3, 4]])]
    #[TestWith([2, 1, 1, []])]
    #[TestWith([1, 3, 0, [1, 2, 3]])]
    public function countsTheIndexesOfASpanByItsStep(int $first, int $last, int $step, array $positions): void
    {
        self::assertSame($positions, (new KeyBounds(first: $first, last: $last, step: $step))->positions());
    }

    #[Test]
    public function fitsOnlySpansInsideTheArguments(): void
    {
        self::assertTrue((new KeyBounds(first: 1, last: 3, step: 1))->fits(4));
        self::assertFalse((new KeyBounds(first: 1, last: 4, step: 1))->fits(4));
        self::assertTrue((new KeyBounds(first: 2, last: 2, step: 1))->fits(3));
        self::assertFalse((new KeyBounds(first: 3, last: 2, step: 1))->fits(4));
        self::assertFalse((new KeyBounds(first: -1, last: 2, step: 1))->fits(4));
        self::assertTrue((new KeyBounds(first: 0, last: 0, step: 1))->fits(1));
        self::assertSame([], (new KeyBounds(first: 3, last: 2, step: 1))->positions());
        self::assertSame([1, 3], (new KeyBounds(first: 1, last: 4, step: 2))->positions());
        self::assertSame([2], (new KeyBounds(first: 2, last: 2, step: 0))->positions());
    }

    #[Test]
    public function leavesUnknownRulesUndescribed(): void
    {
        self::assertFalse((new UnknownSearch())->isKnown());
        self::assertNull((new UnknownSearch())->start(['SORT', 'k']));
        self::assertFalse((new UnknownKeys())->isKnown());
        self::assertNull((new UnknownKeys())->bounds(['SORT', 'k'], 1));
    }

    #[Test]
    public function findsThePositionsOfItsKeys(): void
    {
        $mset = new KeySpec(
            flags: [KeyFlag::Overwrite, KeyFlag::Update],
            beginSearch: new IndexSearch(1),
            findKeys: new RangeKeys(lastKey: -1, step: 2, limit: 0),
        );

        self::assertSame([1, 3], $mset->positions(['MSET', 'a', '1', 'b', '2']));
        self::assertSame([1, 3], $mset->positions(['MSET', 'a', '1', 'b']), 'the command, not the key search, reports the missing value');
        self::assertSame([], $mset->positions(['MSET']), 'an index past the arguments yields no key');
    }

    #[Test]
    public function returnsNoPositionsWhenTheKeywordIsAbsent(): void
    {
        $store = new KeySpec(
            flags: [KeyFlag::Overwrite],
            beginSearch: new KeywordSearch('STORE', 6),
            findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0),
        );

        self::assertSame([], $store->positions(['GEORADIUS', 'g', '0', '0', '1', 'km']));
        self::assertSame([7], $store->positions(['GEORADIUS', 'g', '0', '0', '1', 'km', 'STORE', 'd']));
    }

    #[Test]
    public function returnsNullWhenTheRuleCannotApply(): void
    {
        $eval = new KeySpec(
            flags: [KeyFlag::ReadWrite],
            beginSearch: new IndexSearch(2),
            findKeys: new KeyNumKeys(keyNumIndex: 0, firstKey: 1, step: 1),
        );
        $unknown = new KeySpec(flags: [KeyFlag::ReadOnly], beginSearch: new UnknownSearch(), findKeys: new UnknownKeys());
        $unknownKeys = new KeySpec(flags: [KeyFlag::ReadOnly], beginSearch: new IndexSearch(1), findKeys: new UnknownKeys());
        $unknownSearch = new KeySpec(flags: [KeyFlag::ReadOnly], beginSearch: new UnknownSearch(), findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0));
        $pastTheEnd = new KeySpec(flags: [KeyFlag::ReadOnly], beginSearch: new IndexSearch(1), findKeys: new RangeKeys(lastKey: 2, step: 1, limit: 0));

        self::assertNull($eval->positions(['EVAL', 's', '0']));
        self::assertNull($eval->positions(['EVAL', 's', 'x']));
        self::assertNull($unknown->positions(['EXEC', 'NX', 'a']));
        self::assertNull($unknownKeys->positions(['CMD', 'a']));
        self::assertNull($unknownSearch->positions(['CMD', 'a']));
        self::assertNull($pastTheEnd->positions(['CMD', 'a', 'b']));
        self::assertSame([1, 2, 3], $pastTheEnd->positions(['CMD', 'a', 'b', 'c']));
    }

    #[Test]
    public function readsItsFlags(): void
    {
        $readOnly = new KeySpec(flags: [KeyFlag::ReadOnly, KeyFlag::Access], beginSearch: new IndexSearch(1), findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0));
        $channel = new KeySpec(flags: [KeyFlag::NotKey], beginSearch: new IndexSearch(1), findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0));
        $incomplete = new KeySpec(flags: [KeyFlag::ReadOnly, KeyFlag::Incomplete], beginSearch: new KeywordSearch('STREAMS', 1), findKeys: new RangeKeys(lastKey: -1, step: 1, limit: 2));
        $unknown = new KeySpec(flags: [KeyFlag::ReadOnly], beginSearch: new UnknownSearch(), findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0));
        $unknownKeys = new KeySpec(flags: [KeyFlag::ReadOnly], beginSearch: new IndexSearch(1), findKeys: new UnknownKeys());

        self::assertTrue($readOnly->isReadOnly());
        self::assertTrue($readOnly->has(KeyFlag::Access));
        self::assertFalse($readOnly->has(KeyFlag::Insert));
        self::assertFalse($readOnly->isNotKey());
        self::assertFalse($readOnly->isPartial());
        self::assertTrue($channel->isNotKey());
        self::assertFalse($channel->isReadOnly());
        self::assertTrue($incomplete->isPartial());
        self::assertTrue($unknown->isPartial());
        self::assertTrue($unknownKeys->isPartial());
    }
}
