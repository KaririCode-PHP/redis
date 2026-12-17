<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Catalog;

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\Generated\CommandTable;
use KaririCode\Redis\Enum\CommandFlag;
use KaririCode\Redis\Enum\KeyFlag;
use KaririCode\Redis\Enum\RequestPolicy;
use KaririCode\Redis\Enum\ResponsePolicy;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\CommandSpec;
use KaririCode\Redis\ValueObject\IndexSearch;
use KaririCode\Redis\ValueObject\KeyNumKeys;
use KaririCode\Redis\ValueObject\KeySpec;
use KaririCode\Redis\ValueObject\KeywordSearch;
use KaririCode\Redis\ValueObject\RangeKeys;
use KaririCode\Redis\ValueObject\UnknownKeys;
use KaririCode\Redis\ValueObject\UnknownSearch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The catalog against the official metadata of Redis 8.12.2 and Valkey
 * 9.2.2: lookups, the fields of a specification, the differences between
 * the families and every entry of both tables (ADR-006, SPEC-001 §5).
 */
#[CoversClass(CommandCatalog::class)]
#[CoversClass(CommandSpec::class)]
#[CoversClass(KeySpec::class)]
final class CommandCatalogTest extends TestCase
{
    #[Test]
    public function describesACommandWithItsMetadata(): void
    {
        $get = (new CommandCatalog())->find('GET');

        self::assertNotNull($get);
        self::assertSame('GET', $get->name);
        self::assertSame(ServerFamily::Redis, $get->family);
        self::assertSame(2, $get->arity);
        self::assertSame([CommandFlag::ReadOnly, CommandFlag::Fast], $get->flags);
        self::assertTrue($get->has(CommandFlag::Fast));
        self::assertFalse($get->has(CommandFlag::Write));
        self::assertSame('1.0.0', $get->since);
        self::assertSame('string', $get->group);
        self::assertFalse($get->isContainer);
        self::assertNull($get->deprecatedSince);
        self::assertNull($get->requestPolicy);
        self::assertNull($get->responsePolicy);
        self::assertFalse($get->nondeterministicOutput);
        self::assertFalse($get->nondeterministicOutputOrder);
        self::assertCount(1, $get->keySpecs);
        self::assertSame([KeyFlag::ReadOnly, KeyFlag::Access], $get->keySpecs[0]->flags);
        self::assertEquals(new IndexSearch(1), $get->keySpecs[0]->beginSearch);
        self::assertEquals(new RangeKeys(lastKey: 0, step: 1, limit: 0), $get->keySpecs[0]->findKeys);
    }

    #[Test]
    #[TestWith(['get'])]
    #[TestWith(['Get'])]
    #[TestWith(['GET'])]
    public function findsNamesInAnyCase(string $name): void
    {
        self::assertSame('GET', (new CommandCatalog())->find($name)?->name);
    }

    #[Test]
    public function returnsTheSameSpecificationForTheSameName(): void
    {
        $catalog = new CommandCatalog();

        self::assertSame($catalog->find('SET'), $catalog->find('set'));
        self::assertNotSame($catalog->find('SET'), $catalog->find('SET', ServerFamily::Valkey));
    }

    #[Test]
    public function returnsNullForAnUnknownCommand(): void
    {
        $catalog = new CommandCatalog();

        self::assertNull($catalog->find('NOPE'));
        self::assertNull($catalog->find(''));
        self::assertNull($catalog->resolve([]));
        self::assertNull($catalog->resolve(['NOPE', 'GET']));
    }

    #[Test]
    public function keepsOneTablePerFamily(): void
    {
        $catalog = new CommandCatalog();

        self::assertNull($catalog->find('DELIFEQ', ServerFamily::Redis));
        self::assertSame('9.0.0', self::spec('DELIFEQ', ServerFamily::Valkey)->since);
        self::assertSame('8.4.0', self::spec('DIGEST', ServerFamily::Redis)->since);
        self::assertNull($catalog->find('DIGEST', ServerFamily::Valkey));
        self::assertSame('8.4.0', self::spec('MSETEX', ServerFamily::Redis)->since);
        self::assertSame('9.1.0', self::spec('MSETEX', ServerFamily::Valkey)->since);
        self::assertSame(ServerFamily::Valkey, self::spec('GET', ServerFamily::Valkey)->family);
    }

    #[Test]
    public function resolvesSubcommandsFromTheWordsOfACall(): void
    {
        $catalog = new CommandCatalog();

        self::assertSame('CLIENT SETINFO', $catalog->resolve(['client', 'setinfo', 'LIB-NAME', 'x'])?->name);
        self::assertSame('CLIENT SETINFO', self::spec('client setinfo')->name);
        self::assertSame('CLIENT INFO', $catalog->resolve(['CLIENT', 'INFO'])?->name);
        self::assertSame('CLIENT', $catalog->resolve(['CLIENT'])?->name);
        self::assertSame('CLIENT', $catalog->resolve(['CLIENT', 'NOPE'])?->name);
        self::assertSame('GET', $catalog->resolve(['GET', 'SETINFO'])?->name);
        self::assertTrue(self::spec('CLIENT')->isContainer);
        self::assertSame('7.2.0', self::spec('CLIENT SETINFO')->since);
    }

    #[Test]
    public function readsTheClusterTips(): void
    {
        self::assertSame([RequestPolicy::MultiShard, ResponsePolicy::AggregateSum], self::policies(self::spec('DEL')));
        self::assertSame([RequestPolicy::AllShards, null], self::policies(self::spec('KEYS')));
        self::assertSame([RequestPolicy::Special, ResponsePolicy::Special], self::policies(self::spec('SCAN')));
        self::assertSame([RequestPolicy::AllShards, ResponsePolicy::AggregateMin], self::policies(self::spec('WAIT')));
        self::assertSame([RequestPolicy::AllNodes, ResponsePolicy::AllSucceeded], self::policies(self::spec('CONFIG SET')));
        self::assertTrue(self::spec('KEYS')->nondeterministicOutputOrder);
        self::assertFalse(self::spec('KEYS')->nondeterministicOutput);
        self::assertTrue(self::spec('RANDOMKEY')->nondeterministicOutput);
    }

    #[Test]
    public function tellsReadOnlyBlockingAndDeprecatedCommands(): void
    {
        self::assertTrue(self::spec('GET')->isReadOnly());
        self::assertTrue(self::spec('SMEMBERS')->isReadOnly());
        self::assertFalse(self::spec('SET')->isReadOnly());
        self::assertFalse(self::spec('PING')->isReadOnly());
        self::assertTrue(self::spec('BLPOP')->isBlocking());
        self::assertTrue(self::spec('WAIT')->isBlocking());
        self::assertFalse(self::spec('LPOP')->isBlocking());
        self::assertSame('6.2.0', self::spec('GEORADIUS')->deprecatedSince);
    }

    /** A command flagged `READONLY` that writes one of its keys is not for replicas. */
    #[Test]
    public function needsTheFlagAndEveryKeyToCallACommandReadOnly(): void
    {
        $readOnlyKey = new KeySpec(flags: [KeyFlag::ReadOnly], beginSearch: new IndexSearch(1), findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0));
        $writtenKey = new KeySpec(flags: [KeyFlag::ReadWrite], beginSearch: new IndexSearch(2), findKeys: new RangeKeys(lastKey: 0, step: 1, limit: 0));
        $get = self::spec('GET');

        self::assertFalse(self::withKeys($get, [$readOnlyKey, $writtenKey])->isReadOnly());
        self::assertTrue(self::withKeys($get, [$readOnlyKey])->isReadOnly());
        self::assertTrue(self::withKeys($get, [])->isReadOnly());
    }

    /** `GEORADIUS` reads one key and writes another: not for replicas, whatever its main flag. */
    #[Test]
    public function needsEveryKeyReadOnlyToCallACommandReadOnly(): void
    {
        self::assertFalse(self::spec('GEORADIUS')->isReadOnly());
        self::assertTrue(self::spec('GEORADIUS_RO')->isReadOnly());
        self::assertTrue(self::spec('LCS')->isReadOnly());
    }

    #[Test]
    public function marksTheKeySpecificationsTheServerLeavesIncomplete(): void
    {
        $catalog = new CommandCatalog();

        foreach (['SORT', 'SORT_RO', 'MIGRATE', 'XREAD', 'XREADGROUP', 'GEORADIUS', 'GEORADIUSBYMEMBER'] as $name) {
            self::assertFalse(self::spec($name)->hasCompleteKeySpecs(), $name);
        }
        self::assertFalse(self::spec('EXEC', ServerFamily::Valkey)->hasCompleteKeySpecs());
        self::assertTrue(self::spec('EXEC', ServerFamily::Redis)->hasCompleteKeySpecs());
        self::assertTrue(self::spec('MSET')->hasCompleteKeySpecs());
    }

    /** `getKeysFromCommandWithSpecs()` asks the command's own function for partial specifications and variable flags. */
    #[Test]
    public function tellsWhenTheServerFindsKeysWithTheCommandsOwnFunction(): void
    {
        self::assertTrue(self::spec('SORT')->findsKeysNatively(), 'incomplete');
        self::assertTrue(self::spec('EXEC', ServerFamily::Valkey)->findsKeysNatively(), 'unknown');
        self::assertTrue(self::spec('SET')->findsKeysNatively(), 'variable flags');
        self::assertTrue(self::spec('GEORADIUS', ServerFamily::Valkey)->findsKeysNatively(), 'variable flags, complete');
        self::assertTrue(self::spec('GEORADIUS', ServerFamily::Valkey)->hasCompleteKeySpecs());
        self::assertFalse(self::spec('GET')->findsKeysNatively());
        self::assertFalse(self::spec('PING')->findsKeysNatively());
    }

    #[Test]
    public function buildsEveryKindOfKeySpecification(): void
    {
        $xread = self::spec('XREAD')->keySpecs[0];
        $eval = self::spec('EVAL')->keySpecs[0];
        $exec = self::spec('EXEC', ServerFamily::Valkey)->keySpecs[0];

        self::assertEquals(new KeywordSearch('STREAMS', 1), $xread->beginSearch);
        self::assertEquals(new RangeKeys(lastKey: -1, step: 1, limit: 2), $xread->findKeys);
        self::assertTrue($xread->has(KeyFlag::Incomplete));
        self::assertEquals(new KeyNumKeys(keyNumIndex: 0, firstKey: 1, step: 1), $eval->findKeys);
        self::assertEquals(new UnknownSearch(), $exec->beginSearch);
        self::assertEquals(new UnknownKeys(), $exec->findKeys);
    }

    #[Test]
    public function acceptsTheArgumentCountsOfTheArity(): void
    {
        $get = self::spec('GET');
        $set = self::spec('SET');

        self::assertTrue($get->acceptsArgumentCount(2));
        self::assertFalse($get->acceptsArgumentCount(1));
        self::assertFalse($get->acceptsArgumentCount(3));
        self::assertFalse($set->acceptsArgumentCount(2));
        self::assertTrue($set->acceptsArgumentCount(3));
        self::assertTrue($set->acceptsArgumentCount(9));
        self::assertTrue(self::withArity($get, 0)->acceptsArgumentCount(0), 'an arity of 0 is exact, not a minimum');
        self::assertFalse(self::withArity($get, 0)->acceptsArgumentCount(1));
    }

    #[Test]
    public function listsEveryNameOfAFamilySorted(): void
    {
        $catalog = new CommandCatalog();

        foreach ([[ServerFamily::Redis, 480], [ServerFamily::Valkey, 451]] as [$family, $count]) {
            $names = $catalog->names($family);
            $sorted = $names;
            sort($sorted, SORT_STRING);

            self::assertCount($count, $names);
            self::assertSame($sorted, $names);
        }
    }

    /** Every entry of both tables maps onto the enums, so a lookup never fails on a value. */
    #[Test]
    public function buildsEveryEntryOfBothTables(): void
    {
        $catalog = new CommandCatalog();

        foreach ([ServerFamily::Redis, ServerFamily::Valkey] as $family) {
            foreach ($catalog->names($family) as $name) {
                $spec = $catalog->find($name, $family);
                self::assertNotNull($spec, $name);
                self::assertSame($name, $spec->name);
                self::assertNotSame(0, $spec->arity, $name);
            }
        }
    }

    #[Test]
    public function recordsTheSourcesItWasGeneratedFrom(): void
    {
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', CommandTable::REDIS_COMMIT);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', CommandTable::VALKEY_COMMIT);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', CommandTable::REDIS_SOURCES_SHA256);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', CommandTable::VALKEY_SOURCES_SHA256);
    }

    /** @return array{RequestPolicy|null, ResponsePolicy|null} */
    private static function policies(CommandSpec $spec): array
    {
        return [$spec->requestPolicy, $spec->responsePolicy];
    }

    private static function withArity(CommandSpec $spec, int $arity): CommandSpec
    {
        return new CommandSpec(
            name: $spec->name,
            family: $spec->family,
            arity: $arity,
            flags: $spec->flags,
            keySpecs: $spec->keySpecs,
            requestPolicy: $spec->requestPolicy,
            responsePolicy: $spec->responsePolicy,
            nondeterministicOutput: $spec->nondeterministicOutput,
            nondeterministicOutputOrder: $spec->nondeterministicOutputOrder,
            since: $spec->since,
            group: $spec->group,
            isContainer: $spec->isContainer,
            deprecatedSince: $spec->deprecatedSince,
        );
    }

    /** @param list<KeySpec> $keySpecs */
    private static function withKeys(CommandSpec $spec, array $keySpecs): CommandSpec
    {
        return new CommandSpec(
            name: $spec->name,
            family: $spec->family,
            arity: $spec->arity,
            flags: $spec->flags,
            keySpecs: $keySpecs,
            requestPolicy: $spec->requestPolicy,
            responsePolicy: $spec->responsePolicy,
            nondeterministicOutput: $spec->nondeterministicOutput,
            nondeterministicOutputOrder: $spec->nondeterministicOutputOrder,
            since: $spec->since,
            group: $spec->group,
            isContainer: $spec->isContainer,
            deprecatedSince: $spec->deprecatedSince,
        );
    }

    private static function spec(string $name, ServerFamily $family = ServerFamily::Redis): CommandSpec
    {
        $spec = (new CommandCatalog())->find($name, $family);
        self::assertNotNull($spec, $name);

        return $spec;
    }
}
