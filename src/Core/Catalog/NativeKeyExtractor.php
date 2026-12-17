<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Catalog;

use KaririCode\Redis\ValueObject\KeyPositions;

/**
 * Complete key extraction for the commands whose key specifications the
 * server marks incomplete or unknown, mirroring the server's own `*GetKeys`
 * functions: `SORT` and `SORT_RO`, `MIGRATE`, `XREAD` and `XREADGROUP`,
 * `GEORADIUS` and `GEORADIUSBYMEMBER`, and Valkey's conditional `EXEC`
 * (ADR-006).
 *
 * Preconditions: `$argv` holds the words as sent, the command name at 0.
 * Each function returns what the server's returns for the same words,
 * including no keys for the syntax errors it detects. `XREAD` and
 * `XREADGROUP` accept the options of both families before `STREAMS`
 * (Redis 8.12 adds `CLAIM`, `MAXCOUNT` and `MAXSIZE`): for every call either
 * server accepts, the keys are the same.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example: `(new NativeKeyExtractor())->extract('XREAD', ['XREAD', 'STREAMS', 'a', 'b', '0', '0'])?->keys === [2, 3]`.
 *
 * References: redis/redis 8.12.2 `src/db.c` (`sortGetKeys`,
 * `sortROGetKeys`, `migrateGetKeys`, `xreadGetKeys`, `georadiusGetKeys`);
 * valkey-io/valkey 9.2.2 `src/multi.c` (`execGetKeys`); ADR-006;
 * SPEC-001 §5.3.
 *
 * @internal
 */
final readonly class NativeKeyExtractor
{
    /** `SORT` options with the number of words each one takes. */
    private const array SORT_OPTIONS = ['LIMIT' => 2, 'GET' => 1, 'BY' => 1];

    /** Options of `XREAD`/`XREADGROUP` before `STREAMS`, with their argument counts. */
    private const array STREAM_READ_OPTIONS = [
        'BLOCK' => 1,
        'COUNT' => 1,
        'GROUP' => 2,
        'NOACK' => 0,
        'CLAIM' => 1,
        'MAXCOUNT' => 1,
        'MAXSIZE' => 1,
    ];

    /** Options of `MIGRATE` before `KEYS`, with their argument counts. */
    private const array MIGRATE_OPTIONS = ['COPY' => 0, 'REPLACE' => 0, 'AUTH' => 1, 'AUTH2' => 2];

    /** Conditions of Valkey's `EXEC`, with the words after the key. */
    private const array EXEC_CONDITIONS = ['IFEQ' => 2, 'IFNE' => 2, 'NX' => 1, 'XX' => 1];

    /** The first argument `MIGRATE` reads options from. */
    private const int MIGRATE_FIRST_OPTION = 6;

    /** The first argument `GEORADIUS` reads `STORE` and `STOREDIST` from. */
    private const int GEORADIUS_FIRST_OPTION = 5;

    /**
     * The keys of a call, or null when the command has no native extractor.
     *
     * @param list<string> $argv
     */
    public function extract(string $command, array $argv): ?KeyPositions
    {
        return match (strtoupper($command)) {
            'SORT' => self::sort($argv, allowsStore: true),
            'SORT_RO' => self::sort($argv, allowsStore: false),
            'MIGRATE' => self::migrate($argv),
            'XREAD', 'XREADGROUP' => self::streamRead($argv),
            'GEORADIUS', 'GEORADIUSBYMEMBER' => self::geoRadius($argv),
            'EXEC' => self::conditionalExec($argv),
            default => null,
        };
    }

    /**
     * The sorted key at 1 and, for `SORT`, the destination of the last
     * `STORE`, as `sortGetKeys()` keeps one destination. `BY` and `GET`
     * patterns are reported apart: they name keys the server reads by
     * pattern, which cluster mode refuses outside the key's slot.
     *
     * @param list<string> $argv
     */
    private static function sort(array $argv, bool $allowsStore): KeyPositions
    {
        $count = count($argv);
        if ($count < 2) {
            return KeyPositions::none();
        }

        $store = null;
        $patterns = [];
        for ($index = 2; $index < $count; ++$index) {
            $token = strtoupper($argv[$index]);
            if ($token === 'STORE' && $index + 1 < $count) {
                $store = $allowsStore ? $index + 1 : $store;
                ++$index;
                continue;
            }
            if (self::isSortPattern($token, $argv[$index + 1] ?? null)) {
                $patterns[] = $index + 1;
            }
            $index += self::SORT_OPTIONS[$token] ?? 0;
        }

        return KeyPositions::of(keys: $store === null ? [1] : [1, $store], patterns: $patterns);
    }

    /** `BY nosort` and `GET #` name no key; every other pattern does. */
    private static function isSortPattern(string $token, ?string $value): bool
    {
        return $value !== null
            && (($token === 'BY' && strcasecmp($value, 'nosort') !== 0) || ($token === 'GET' && $value !== '#'));
    }

    /**
     * The key at 3, or the keys after `KEYS` when the key at 3 is empty: a
     * non-empty key with `KEYS` is a syntax error the command reports.
     *
     * @param list<string> $argv
     */
    private static function migrate(array $argv): KeyPositions
    {
        $count = count($argv);
        for ($index = self::MIGRATE_FIRST_OPTION; $index < $count; ++$index) {
            $token = strtoupper($argv[$index]);
            if ($token === 'KEYS') {
                return $argv[3] === '' ? self::span(first: $index + 1, last: $count - 1) : KeyPositions::none();
            }
            $index += self::MIGRATE_OPTIONS[$token] ?? 0;
        }

        return $count > 3 ? KeyPositions::of([3]) : KeyPositions::none();
    }

    /**
     * The streams after `STREAMS`: the first half of the remaining words,
     * the second half being their IDs.
     *
     * @param list<string> $argv
     */
    private static function streamRead(array $argv): KeyPositions
    {
        $count = count($argv);
        $streams = null;
        for ($index = 1; $index < $count && $streams === null; ++$index) {
            $token = strtoupper($argv[$index]);
            if ($token === 'STREAMS') {
                $streams = $index;
            } elseif (!isset(self::STREAM_READ_OPTIONS[$token])) {
                break;
            } else {
                $index += self::STREAM_READ_OPTIONS[$token];
            }
        }

        if ($streams === null) {
            return KeyPositions::none();
        }

        $remaining = $count - $streams - 1;

        return $remaining % 2 === 0 ? self::span(first: $streams + 1, last: $streams + intdiv($remaining, 2)) : KeyPositions::none();
    }

    /**
     * The key at 1 and the destination of the last `STORE` or `STOREDIST`.
     *
     * @param list<string> $argv
     */
    private static function geoRadius(array $argv): KeyPositions
    {
        if (count($argv) < 2) {
            return KeyPositions::none();
        }

        $stored = null;
        for ($index = self::GEORADIUS_FIRST_OPTION; $index < count($argv) - 1; ++$index) {
            if (in_array(needle: strtoupper($argv[$index]), haystack: ['STORE', 'STOREDIST'], strict: true)) {
                $stored = $index + 1;
                ++$index;
            }
        }

        return KeyPositions::of($stored === null ? [1] : [1, $stored]);
    }

    /**
     * The key of each condition; any malformed condition yields no keys at
     * all, as `execGetKeys()` returns.
     *
     * @param list<string> $argv
     */
    private static function conditionalExec(array $argv): KeyPositions
    {
        $keys = [];
        $count = count($argv);
        $index = 1;
        while ($index < $count) {
            $arguments = self::EXEC_CONDITIONS[strtoupper($argv[$index])] ?? null;
            if ($arguments === null || $index + $arguments >= $count) {
                return KeyPositions::none();
            }
            $keys[] = $index + 1;
            $index += $arguments + 1;
        }

        return KeyPositions::of($keys);
    }

    /** The indexes from `first` to `last`; none when the span is empty. */
    private static function span(int $first, int $last): KeyPositions
    {
        return $first > $last ? KeyPositions::none() : KeyPositions::of(range($first, $last));
    }
}
