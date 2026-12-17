<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\Generated\CommandTable;
use KaririCode\Redis\Core\Catalog\KeyExtractor;
use KaririCode\Redis\Core\Catalog\NativeKeyExtractor;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The keys the extractor finds against the keys `COMMAND GETKEYS` returns
 * for the same words, on every server the environment names: each begin
 * search and find rule, the native extractors, and commands newer servers
 * add. A call the running server does not know is skipped, naming it, and
 * so are the calls whose keys a later server release changed, on any version
 * but the pinned one the catalog describes.
 */
#[CoversClass(KeyExtractor::class)]
#[CoversClass(NativeKeyExtractor::class)]
final class KeyExtractionAgreementTest extends ServerTestCase
{
    /** Calls whose `COMMAND GETKEYS` answer changed after Redis 7.0: the last destination wins; a merge without sources has a key. */
    private const array CHANGED = ['GEORADIUS g 0 0 10 km WITHDIST STORE a STOREDIST b', 'PFMERGE dst'];

    /** @return iterable<string, array{ServerFamily, list<string>}> */
    public static function calls(): iterable
    {
        $shared = [
            ['GET', 'a'],
            ['SET', 'k', 'v', 'NX', 'GET', 'EX', '10'],
            ['DEL', 'a', 'b', 'c'],
            ['MGET', 'a', 'b'],
            ['MSET', 'a', '1', 'b', '2'],
            ['RENAME', 'a', 'b'],
            ['LMOVE', 'a', 'b', 'LEFT', 'RIGHT'],
            ['BLPOP', 'a', 'b', '0'],
            ['BLMPOP', '0', '2', 'a', 'b', 'LEFT', 'COUNT', '2'],
            ['LMPOP', '1', 'a', 'RIGHT'],
            ['ZUNIONSTORE', 'dst', '2', 'a', 'b', 'WEIGHTS', '1', '2', 'AGGREGATE', 'MAX'],
            ['ZINTER', '2', 'a', 'b', 'WITHSCORES'],
            ['ZDIFF', '1', 'a'],
            ['SINTERCARD', '2', 'a', 'b', 'LIMIT', '5'],
            ['EVAL', 'return 1', '2', 'k1', 'k2', 'arg'],
            ['EVAL', 'return 1', '0'],
            ['EVAL_RO', 'return 1', '1', 'k'],
            ['FCALL', 'f', '1', 'k', 'arg'],
            ['BITOP', 'AND', 'dst', 'a', 'b'],
            ['BITFIELD', 'k', 'GET', 'u8', '0'],
            ['XINFO', 'STREAM', 's', 'FULL', 'COUNT', '5'],
            ['XGROUP', 'CREATE', 's', 'g', '$', 'MKSTREAM'],
            ['XADD', 's', 'MAXLEN', '~', '100', '*', 'f', 'v'],
            ['XREAD', 'COUNT', '2', 'BLOCK', '0', 'STREAMS', 'a', 'b', '0', '0'],
            ['XREADGROUP', 'GROUP', 'g', 'c', 'NOACK', 'STREAMS', 's', '>'],
            ['XREADGROUP', 'GROUP', 'STREAMS', 'c', 'STREAMS', 'STREAMS', '>'],
            ['SORT', 'list', 'BY', 'w_*', 'LIMIT', '0', '5', 'GET', '#', 'ALPHA', 'STORE', 'out'],
            ['SORT', 'list', 'STORE', 'a', 'STORE', 'b'],
            ['SORT_RO', 'list', 'ALPHA'],
            ['MIGRATE', 'h', '6379', 'k', '0', '5000'],
            ['MIGRATE', 'h', '6379', '', '0', '5000', 'COPY', 'REPLACE', 'AUTH2', 'u', 'p', 'KEYS', 'a', 'b'],
            ['GEORADIUS', 'g', '0', '0', '10', 'km', 'WITHDIST', 'STORE', 'a', 'STOREDIST', 'b'],
            ['GEORADIUSBYMEMBER', 'g', 'm', '10', 'km', 'STORE', 'dst'],
            ['GEOSEARCHSTORE', 'dst', 'src', 'FROMMEMBER', 'm', 'BYRADIUS', '10', 'km'],
            ['PFMERGE', 'dst', 'a', 'b'],
            ['PFMERGE', 'dst'],
            ['PFCOUNT', 'a', 'b'],
            ['OBJECT', 'ENCODING', 'k'],
            ['MEMORY', 'USAGE', 'k', 'SAMPLES', '5'],
            ['WATCH', 'a', 'b'],
            ['LCS', 'a', 'b', 'LEN'],
            ['COPY', 'a', 'b', 'REPLACE'],
            ['GETEX', 'k', 'PERSIST'],
            ['HSET', 'h', 'f', 'v'],
            ['SMOVE', 'a', 'b', 'm'],
        ];

        foreach ([ServerFamily::Redis, ServerFamily::Valkey] as $family) {
            foreach ($shared as $argv) {
                yield $family->value . ' ' . implode(' ', $argv) => [$family, $argv];
            }
        }

        yield 'redis MSETEX' => [ServerFamily::Redis, ['MSETEX', '2', 'a', '1', 'b', '2', 'EX', '10']];
        yield 'redis XREADGROUP CLAIM' => [ServerFamily::Redis, ['XREADGROUP', 'GROUP', 'g', 'c', 'CLAIM', '100', 'STREAMS', 's', '>']];
        yield 'redis DIGEST' => [ServerFamily::Redis, ['DIGEST', 'k']];
        yield 'redis DELEX' => [ServerFamily::Redis, ['DELEX', 'k', 'IFEQ', 'v']];
        yield 'valkey MSETEX' => [ServerFamily::Valkey, ['MSETEX', '2', 'a', '1', 'b', '2']];
        yield 'valkey DELIFEQ' => [ServerFamily::Valkey, ['DELIFEQ', 'k', 'v']];
        yield 'valkey EXEC conditions' => [ServerFamily::Valkey, ['EXEC', 'IFEQ', 'a', 'v', 'NX', 'b', 'XX', 'c']];
    }

    /** @param list<string> $argv */
    #[Test]
    #[DataProvider('calls')]
    public function findsTheKeysTheServerReports(ServerFamily $family, array $argv): void
    {
        $connection = $this->connect($family);
        $pinned = $family === ServerFamily::Valkey ? CommandTable::VALKEY_TAG : CommandTable::REDIS_TAG;
        if (in_array(needle: implode(' ', $argv), haystack: self::CHANGED, strict: true) && self::version($connection) !== $pinned) {
            self::markTestSkipped(sprintf('The keys of this call changed after the server\'s version; the catalog follows %s %s.', $family->name, $pinned));
        }
        $info = $connection->call('COMMAND', 'INFO', $argv[0]);
        if (!is_array($info) || ($info[0] ?? null) === null) {
            self::markTestSkipped(sprintf('The %s server does not know %s.', $family->name, $argv[0]));
        }

        $reported = $connection->call('COMMAND', 'GETKEYS', ...$argv);
        if ($reported instanceof ErrorReply) {
            self::assertStringNotContainsString('Invalid number of arguments', $reported->message);
            self::assertStringNotContainsString('Invalid command specified', $reported->message);
            $reported = [];
        }
        self::assertIsArray($reported);
        $reported = array_map(static fn(mixed $key): string => is_string($key) ? $key : self::fail('a key that is not a string'), $reported);

        $spec = (new CommandCatalog())->resolve($argv, $family);
        self::assertNotNull($spec, 'the catalog knows ' . $argv[0]);
        $found = (new KeyExtractor())->extract($spec, $argv)->names($argv);

        sort($reported, SORT_STRING);
        sort($found, SORT_STRING);
        self::assertSame($reported, $found);
    }
}
