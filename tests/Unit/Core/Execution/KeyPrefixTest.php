<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Execution;

use KaririCode\Redis\Core\Execution\KeyPrefix;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\KeysUnknownException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Key;
use KaririCode\Redis\ValueObject\Reply\Map;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The key prefix of ADR-015 (SPEC-001 §13.6): on every key a command names,
 * where the key specifications put it, and off every key a reply names.
 */
#[CoversClass(KeyPrefix::class)]
final class KeyPrefixTest extends TestCase
{
    /** @return iterable<string, array{Command, list<string>}> */
    public static function commands(): iterable
    {
        yield 'one key' => [Command::of('GET', 'user:1'), ['GET', 'app:user:1']];
        yield 'every key of a range' => [Command::of('MGET', 'a', 'b', 'c'), ['MGET', 'app:a', 'app:b', 'app:c']];
        yield 'keys between values' => [Command::of('MSET', 'a', '1', 'b', '2'), ['MSET', 'app:a', '1', 'app:b', '2']];
        yield 'a key count' => [Command::of('LMPOP', 2, 'a', 'b', 'LEFT'), ['LMPOP', '2', 'app:a', 'app:b', 'LEFT']];
        yield 'script KEYS, not ARGV' => [Command::of('EVAL', 'return 1', 2, 'a', 'b', 'arg'), ['EVAL', 'return 1', '2', 'app:a', 'app:b', 'arg']];
        yield 'a block time last' => [Command::of('BLPOP', 'a', 'b', 30), ['BLPOP', 'app:a', 'app:b', '30']];
        yield 'streams by keyword' => [Command::of('XREAD', 'COUNT', 2, 'STREAMS', 's1', 's2', '0', '$'), ['XREAD', 'COUNT', '2', 'STREAMS', 'app:s1', 'app:s2', '0', '$']];
        yield 'SORT and its patterns' => [Command::of('SORT', 'list', 'BY', 'weight_*', 'GET', '#', 'GET', 'obj_*->name', 'STORE', 'dst'), ['SORT', 'app:list', 'BY', 'app:weight_*', 'GET', '#', 'GET', 'app:obj_*->name', 'STORE', 'app:dst']];
        yield 'SORT BY nosort' => [Command::of('SORT', 'list', 'BY', 'nosort'), ['SORT', 'app:list', 'BY', 'nosort']];
        yield 'a subcommand' => [Command::of('OBJECT', 'ENCODING', 'k'), ['OBJECT', 'ENCODING', 'app:k']];
        yield 'a sharded channel only counts for the slot' => [Command::of('SPUBLISH', 'news', 'hi'), ['SPUBLISH', 'news', 'hi']];
        yield 'a channel is no key' => [Command::of('PUBLISH', 'news', 'hi'), ['PUBLISH', 'news', 'hi']];
        yield 'no key' => [Command::of('PING'), ['PING']];
        yield 'a key the caller marked as well' => [Command::of('GET', Key::of('k')), ['GET', 'app:k']];
        yield 'a module command with marked keys' => [Command::of('JSON.SET', Key::of('doc'), '$', '{}'), ['JSON.SET', 'app:doc', '$', '{}']];
    }

    /** @param list<string> $sent */
    #[Test]
    #[DataProvider('commands')]
    public function putsThePrefixOnEveryKeyTheCommandNames(Command $command, array $sent): void
    {
        self::assertSame($sent, new KeyPrefix('app:')->apply($command, ServerFamily::Redis)->words());
    }

    #[Test]
    public function findsKeysInTheCatalogOfTheServersFamily(): void
    {
        $prefix = new KeyPrefix('app:');

        self::assertSame(['PHGET', 'app:doc', 'a.b'], $prefix->apply(Command::of('PHGET', 'doc', 'a.b'), ServerFamily::Valkey)->words(), 'a command of Valkey 9.2');

        $this->expectException(KeysUnknownException::class);
        $this->expectExceptionMessage('"PHGET" was not sent: the catalog does not know its keys and no argument is marked as one; mark them with Key, so the key prefix reaches them.');

        $prefix->apply(Command::of('PHGET', 'doc', 'a.b'), ServerFamily::Redis);
    }

    /** @return iterable<string, array{Command, list<string>}> */
    public static function scans(): iterable
    {
        yield 'no pattern: the prefix\'s keys' => [Command::of('SCAN', 0), ['SCAN', '0', 'MATCH', 'app:*']];
        yield 'a pattern after the prefix' => [Command::of('SCAN', 0, 'MATCH', 'user:*', 'COUNT', 100), ['SCAN', '0', 'MATCH', 'app:user:*', 'COUNT', '100']];
        yield 'the option in lower case' => [Command::of('SCAN', 0, 'COUNT', 10, 'match', 'u*'), ['SCAN', '0', 'COUNT', '10', 'match', 'app:u*']];
        yield 'a type, no pattern' => [Command::of('SCAN', '17', 'TYPE', 'hash'), ['SCAN', '17', 'TYPE', 'hash', 'MATCH', 'app:*']];
        yield 'a pattern word as the cursor' => [Command::of('SCAN', 'MATCH'), ['SCAN', 'MATCH', 'MATCH', 'app:*']];
        yield 'a pattern word as an option\'s value' => [Command::of('SCAN', 0, 'TYPE', 'match', 'MATCH', 'u*'), ['SCAN', '0', 'TYPE', 'match', 'MATCH', 'app:u*']];
        yield 'MATCH without its pattern, which the server refuses' => [Command::of('SCAN', 0, 'MATCH'), ['SCAN', '0', 'MATCH', 'MATCH', 'app:*']];
    }

    /** @param list<string> $sent */
    #[Test]
    #[DataProvider('scans')]
    public function scansOnlyThePrefixsKeys(Command $command, array $sent): void
    {
        self::assertSame($sent, new KeyPrefix('app:')->apply($command, ServerFamily::Redis)->words());
    }

    #[Test]
    public function escapesTheGlobCharactersOfThePrefixInAPattern(): void
    {
        self::assertSame(['SCAN', '0', 'MATCH', 'a\\*b\\?c\\[1\\]\\\\:*'], new KeyPrefix('a*b?c[1]\\:')->apply(Command::of('SCAN', 0), ServerFamily::Redis)->words());
        self::assertSame(['GET', 'a*b?c[1]\\:k'], new KeyPrefix('a*b?c[1]\\:')->apply(Command::of('GET', 'k'), ServerFamily::Redis)->words(), 'a key takes the prefix as it is');
    }

    /** @return iterable<string, array{Command}> */
    public static function beyondThePrefix(): iterable
    {
        foreach (['FLUSHDB', 'FLUSHALL', 'DBSIZE', 'RANDOMKEY'] as $name) {
            yield $name => [Command::of($name)];
        }

        yield 'KEYS' => [Command::of('KEYS', '*')];
    }

    #[Group('fail-closed')]
    #[Test]
    #[DataProvider('beyondThePrefix')]
    public function refusesWhatReachesBeyondThePrefix(Command $command): void
    {
        try {
            new KeyPrefix('app:')->apply($command, ServerFamily::Redis);
            self::fail($command->name . ' was let through');
        } catch (CommandNotAllowedException $e) {
            self::assertSame('[RD_4762] "' . $command->name . '" was not sent: it reaches every key of the database, beyond the key prefix (ADR-015).', $e->getMessage());
        }
    }

    #[Group('fail-closed')]
    #[Test]
    public function refusesACommandWhoseKeysItCannotFind(): void
    {
        $this->expectException(KeysUnknownException::class);

        new KeyPrefix('app:')->apply(Command::of('JSON.GET', 'doc'), ServerFamily::Redis);
    }

    /** @return iterable<string, array{Command, mixed, mixed}> */
    public static function replies(): iterable
    {
        yield 'BLPOP' => [Command::of('BLPOP', 'app:a', 1), ['app:a', 'job'], ['a', 'job']];
        yield 'BRPOP timed out' => [Command::of('BRPOP', 'app:a', 1), null, null];
        yield 'BZPOPMIN' => [Command::of('BZPOPMIN', 'app:z', 1), ['app:z', 'm', 1.5], ['z', 'm', 1.5]];
        yield 'BZPOPMAX' => [Command::of('BZPOPMAX', 'app:z', 1), ['app:z', 'm', '2'], ['z', 'm', '2']];
        yield 'LMPOP' => [Command::of('LMPOP', 1, 'app:l', 'LEFT'), ['app:l', ['x', 'y']], ['l', ['x', 'y']]];
        yield 'BLMPOP' => [Command::of('BLMPOP', 1, 1, 'app:l', 'LEFT'), ['app:l', ['x']], ['l', ['x']]];
        yield 'ZMPOP' => [Command::of('ZMPOP', 1, 'app:z', 'MIN'), ['app:z', [['m', 1.0]]], ['z', [['m', 1.0]]]];
        yield 'BZMPOP' => [Command::of('BZMPOP', 1, 1, 'app:z', 'MIN'), ['app:z', [['m', '1']]], ['z', [['m', '1']]]];
        yield 'SCAN' => [Command::of('SCAN', 0, 'MATCH', 'app:*'), ['17', ['app:a', 'app:b']], ['17', ['a', 'b']]];
        yield 'SCAN, an empty page' => [Command::of('SCAN', 0, 'MATCH', 'app:*'), ['0', []], ['0', []]];
        yield 'XREAD in RESP2' => [Command::of('XREAD', 'STREAMS', 'app:s', '0'), [['app:s', [['1-0', ['f', 'v']]]]], [['s', [['1-0', ['f', 'v']]]]]];
        yield 'XREADGROUP timed out' => [Command::of('XREADGROUP', 'GROUP', 'g', 'c', 'STREAMS', 'app:s', '>'), null, null];
        yield 'a command whose reply names no key' => [Command::of('MGET', 'app:a'), ['app:x'], ['app:x']];
        yield 'a scalar' => [Command::of('GET', 'app:a'), 'app:x', 'app:x'];
    }

    #[Test]
    #[DataProvider('replies')]
    public function takesThePrefixOffEveryKeyTheReplyNames(Command $command, mixed $reply, mixed $stripped): void
    {
        self::assertSame($stripped, new KeyPrefix('app:')->strip($command, $reply, '127.0.0.1:6379'));
    }

    #[Test]
    public function takesThePrefixOffTheStreamsOfAResp3Map(): void
    {
        $entries = [['1-0', ['f', 'v']]];
        $reply = Map::fromPairs(['app:s1', $entries, 'app:s2', []]);

        $stripped = new KeyPrefix('app:')->strip(Command::of('XREAD', 'STREAMS', 'app:s1', 'app:s2', '0', '0'), $reply, '127.0.0.1:6379');

        self::assertInstanceOf(Map::class, $stripped);
        self::assertSame(['s1', 's2'], $stripped->keys());
        self::assertSame([$entries, []], $stripped->values());
        self::assertSame($reply, new KeyPrefix('app:')->strip(Command::of('HGETALL', 'app:h'), $reply, '127.0.0.1:6379'), 'a map that names no key');
    }

    #[Group('fail-closed')]
    #[Test]
    public function reportsAKeyOutsideThePrefixAsAnUnexpectedReply(): void
    {
        try {
            new KeyPrefix('app:')->strip(Command::of('BLPOP', 'app:a', 1), ['other:a', 'job'], '10.0.0.7:6380');
            self::fail('a key outside the prefix was accepted');
        } catch (UnexpectedReplyException $e) {
            self::assertSame('[RD_4652] A key in the reply lacks the key prefix: the reply names a key the client never asked about.', $e->getMessage());
            self::assertSame(['10.0.0.7:6380', Phase::Read, Execution::Executed, 'BLPOP'], [$e->diagnostics->node, $e->diagnostics->phase, $e->diagnostics->execution, $e->diagnostics->command]);
        }

        $this->expectException(UnexpectedReplyException::class);

        new KeyPrefix('app:')->strip(Command::of('SCAN', 0), ['0', ['app:a', 'b']], '127.0.0.1:6379');
    }

    #[Test]
    public function leavesShapesItDoesNotKnowAsTheyAre(): void
    {
        $prefix = new KeyPrefix('app:');

        self::assertSame([7, 'x'], $prefix->strip(Command::of('BLPOP', 'app:a', 1), [7, 'x'], 'n'), 'a key that is no string');
        self::assertSame(['0', 'not a page'], $prefix->strip(Command::of('SCAN', 0), ['0', 'not a page'], 'n'));
        self::assertSame(['not a stream'], $prefix->strip(Command::of('XREAD', 'STREAMS', 'app:s', '0'), ['not a stream'], 'n'));
        self::assertSame([], $prefix->strip(Command::of('BLPOP', 'app:a', 1), [], 'n'), 'an empty array');
        self::assertSame([[], 'x'], $prefix->strip(Command::of('XREAD', 'STREAMS', 'app:s', '0'), [[], 'x'], 'n'));
        self::assertSame([['s', [], 'more']], $prefix->strip(Command::of('XREAD', 'STREAMS', 'app:s', '0'), [['app:s', [], 'more']], 'n'), 'whatever follows the name is kept');
    }
}
