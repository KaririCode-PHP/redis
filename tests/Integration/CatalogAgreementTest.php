<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\Generated\CommandTable;
use KaririCode\Redis\Enum\CommandFlag;
use KaririCode\Redis\Enum\KeyFlag;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Tests\Support\ServerConnection;
use KaririCode\Redis\ValueObject\CommandSpec;
use KaririCode\Redis\ValueObject\IndexSearch;
use KaririCode\Redis\ValueObject\KeyNumKeys;
use KaririCode\Redis\ValueObject\KeySpec;
use KaririCode\Redis\ValueObject\KeywordSearch;
use KaririCode\Redis\ValueObject\RangeKeys;
use KaririCode\Redis\ValueObject\Reply\Map;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The generated catalog against the `COMMAND` reply of the very server
 * version it was generated from: arity, the command flags the server
 * shows, every key specification and the cluster tips of every command and
 * subcommand. Module commands (Redis 8 loads vectorset) are not the
 * catalog's. The test needs the pinned version and skips, naming it, on
 * any other (ADR-001, ADR-006).
 */
#[CoversClass(CommandCatalog::class)]
final class CatalogAgreementTest extends ServerTestCase
{
    /**
     * The flags `COMMAND` shows (redis/redis 8.12.2 and valkey-io/valkey
     * 9.2.2 `src/server.c`, `addReplyFlagsForCommand`); the others are
     * hidden on purpose or computed (`movablekeys`, `module`).
     */
    private const array SHOWN_FLAGS = [
        'ADMIN', 'ALLOW_BUSY', 'ASKING', 'BLOCKING', 'DENYOOM', 'FAST', 'LOADING', 'NOSCRIPT', 'NO_ASYNC_LOADING', 'NO_AUTH',
        'NO_MANDATORY_KEYS', 'NO_MULTI', 'PUBSUB', 'READONLY', 'SCRIPT_RUNNER', 'SKIP_MONITOR', 'SKIP_SLOWLOG', 'STALE', 'WRITE',
    ];

    /** Commands the source declares and a default build hides from `COMMAND`. */
    private const array HIDDEN = ['BITCONVERT', 'BITROAROP', 'SFLUSH'];

    /** @return iterable<string, array{ServerFamily, string}> */
    public static function families(): iterable
    {
        yield 'Redis' => [ServerFamily::Redis, CommandTable::REDIS_TAG];
        yield 'Valkey' => [ServerFamily::Valkey, CommandTable::VALKEY_TAG];
    }

    #[Test]
    #[DataProvider('families')]
    public function describesEveryCommandAsThePinnedServerDoes(ServerFamily $family, string $tag): void
    {
        $connection = $this->connect($family);
        $version = self::version($connection);
        if ($version !== $tag) {
            self::markTestSkipped(sprintf('The catalog describes %s %s; the server runs %s.', $family->name, $tag, $version));
        }

        $reported = self::reported($connection);
        $catalog = new CommandCatalog();
        $mismatches = [];

        foreach ($reported as $name => $facts) {
            $spec = $catalog->find($name, $family);
            if ($spec === null) {
                $mismatches[] = $name . ': missing from the catalog';
                continue;
            }
            if (self::facts($spec) !== $facts) {
                $mismatches[] = $name . ': ' . json_encode(['catalog' => self::facts($spec), 'server' => $facts]);
            }
        }

        // A server outside Sentinel mode does not report the ONLY_SENTINEL commands.
        $absent = array_filter(
            array_diff($catalog->names($family), array_keys($reported), self::HIDDEN),
            static fn(string $name): bool => $catalog->find(explode(' ', $name)[0], $family)?->has(CommandFlag::OnlySentinel) !== true,
        );

        self::assertSame([], $mismatches);
        self::assertSame([], array_values($absent), 'the server reports every command of the catalog');
        self::assertGreaterThan(400, count($reported));
    }

    /**
     * Every command and subcommand `COMMAND` reports, by catalog name.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function reported(ServerConnection $connection): array
    {
        $commands = $connection->call('COMMAND');
        self::assertIsArray($commands);
        $reported = [];

        foreach ($commands as $command) {
            self::assertIsArray($command);
            if (in_array(needle: 'module', haystack: self::strings($command[2]), strict: true)) {
                continue;
            }
            $reported[self::catalogName($command[0])] = self::serverFacts($command);
            $subcommands = $command[9] ?? [];
            self::assertIsArray($subcommands);
            foreach ($subcommands as $subcommand) {
                self::assertIsArray($subcommand);
                $reported[self::catalogName($subcommand[0])] = self::serverFacts($subcommand);
            }
        }

        ksort($reported, SORT_STRING);

        return $reported;
    }

    private static function catalogName(mixed $reported): string
    {
        self::assertIsString($reported);

        return strtoupper(str_replace('|', ' ', $reported));
    }

    /**
     * @param array<mixed> $command
     * @return array<string, mixed>
     */
    private static function serverFacts(array $command): array
    {
        $flags = array_map(strtoupper(...), self::strings($command[2]));
        $tips = self::strings($command[7]);
        $keySpecs = $command[8];
        self::assertIsArray($keySpecs);

        return [
            'arity' => $command[1],
            'flags' => self::shown($flags),
            'keys' => array_map(self::serverKeySpec(...), array_values($keySpecs)),
            'request' => self::tip($tips, 'request_policy:'),
            'response' => self::tip($tips, 'response_policy:'),
            'nondeterministic' => in_array(needle: 'nondeterministic_output', haystack: $tips, strict: true),
            'nondeterministic order' => in_array(needle: 'nondeterministic_output_order', haystack: $tips, strict: true),
        ];
    }

    /** @return array<string, mixed> */
    private static function facts(CommandSpec $spec): array
    {
        return [
            'arity' => $spec->arity,
            'flags' => self::shown(array_map(static fn(CommandFlag $flag): string => $flag->value, $spec->flags)),
            'keys' => array_map(self::catalogKeySpec(...), $spec->keySpecs),
            'request' => $spec->requestPolicy?->value,
            'response' => $spec->responsePolicy?->value,
            'nondeterministic' => $spec->nondeterministicOutput,
            'nondeterministic order' => $spec->nondeterministicOutputOrder,
        ];
    }

    /** @return list<mixed> */
    private static function serverKeySpec(mixed $keySpec): array
    {
        self::assertInstanceOf(Map::class, $keySpec);
        $begin = $keySpec->get('begin_search');
        $find = $keySpec->get('find_keys');
        self::assertInstanceOf(Map::class, $begin);
        self::assertInstanceOf(Map::class, $find);
        // The reply writes the access flags in upper case and the others in lower case.
        $flags = array_map(strtoupper(...), self::strings($keySpec->get('flags')));
        sort($flags);

        return [$flags, $begin->get('type'), self::pairs($begin->get('spec')), $find->get('type'), self::pairs($find->get('spec'))];
    }

    /** @return list<mixed> */
    private static function catalogKeySpec(KeySpec $keySpec): array
    {
        $flags = array_map(static fn(KeyFlag $flag): string => $flag->value, $keySpec->flags);
        sort($flags);
        $begin = $keySpec->beginSearch;
        $find = $keySpec->findKeys;

        return [
            $flags,
            ...match (true) {
                $begin instanceof IndexSearch => ['index', ['index' => $begin->index]],
                $begin instanceof KeywordSearch => ['keyword', ['keyword' => $begin->keyword, 'startfrom' => $begin->startFrom]],
                default => ['unknown', []],
            },
            ...match (true) {
                $find instanceof RangeKeys => ['range', ['lastkey' => $find->lastKey, 'keystep' => $find->step, 'limit' => $find->limit]],
                $find instanceof KeyNumKeys => ['keynum', ['keynumidx' => $find->keyNumIndex, 'firstkey' => $find->firstKey, 'keystep' => $find->step]],
                default => ['unknown', []],
            },
        ];
    }

    /** @return array<string, mixed> */
    private static function pairs(mixed $map): array
    {
        if (!$map instanceof Map) {
            return [];
        }

        $pairs = [];
        foreach ($map as $key => $value) {
            self::assertIsString($key);
            $pairs[$key] = $value;
        }

        return $pairs;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        self::assertIsArray($value);
        $strings = [];
        foreach ($value as $item) {
            self::assertIsString($item);
            $strings[] = $item;
        }

        return $strings;
    }

    /**
     * @param list<string> $flags
     * @return list<string>
     */
    private static function shown(array $flags): array
    {
        $shown = array_values(array_intersect($flags, self::SHOWN_FLAGS));
        sort($shown);

        return $shown;
    }

    /** @param list<string> $tips */
    private static function tip(array $tips, string $prefix): ?string
    {
        $tip = array_find($tips, static fn(string $tip): bool => str_starts_with($tip, $prefix));

        return $tip === null ? null : substr($tip, strlen($prefix));
    }
}
