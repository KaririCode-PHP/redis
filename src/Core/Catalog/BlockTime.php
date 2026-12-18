<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Catalog;

use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;

/**
 * How long a blocking command asks the server to wait (ADR-009): the
 * timeout argument of the fourteen commands Redis 8.12.2 flags `BLOCKING`,
 * in seconds for the list and sorted-set pops and moves, in milliseconds for
 * `WAIT`, `WAITAOF` and the `BLOCK` option of `XREAD` and `XREADGROUP`. The
 * connection adds it to the read budget of that reply, so a long block does
 * not read as a dead node, and a dead node still fails within the read
 * budget for every other command.
 *
 * Positions follow the argument schemas of `src/commands/*.json` in the
 * pinned sources; the unit suite checks them against those files and checks
 * that every command a catalog flags `BLOCKING` has one.
 *
 * Preconditions: none; an argument that is not a number of the right kind,
 * or a negative one, reads as no block time, and the server refuses the
 * command itself. A block time past `Deadline::LONGEST_MS`, about 31 years,
 * reads as that.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Catalog\BlockTime;
 * use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
 *
 * $times = new BlockTime();
 * assert($times->of(Command::of('BLPOP', 'jobs', 30)) === 30_000);
 * assert($times->of(Command::of('XREAD', 'BLOCK', 500, 'STREAMS', 'events', '$')) === 500);
 * assert($times->of(Command::of('XREAD', 'STREAMS', 'events', '0')) === null);
 * assert($times->of(Command::of('GET', 'k')) === null);
 * ```
 *
 * References: ADR-006; ADR-009; SPEC-001 §6.3; redis/redis 8.12.2
 * `src/commands/*.json`.
 *
 * @internal
 */
final readonly class BlockTime
{
    /** Commands whose timeout, in seconds, is the argument at this index; -1 is the last one. */
    private const array SECONDS_AT = [
        'BLPOP' => -1, 'BRPOP' => -1, 'BZPOPMIN' => -1, 'BZPOPMAX' => -1, 'BRPOPLPUSH' => -1, 'BLMOVE' => -1,
        'BLMOVEM' => 4, 'BZMOVE' => 3, 'BLMPOP' => 0, 'BZMPOP' => 0,
    ];

    /** Commands whose timeout, in milliseconds, is the argument at this index. */
    private const array MILLISECONDS_AT = ['WAIT' => 1, 'WAITAOF' => 2];

    /** Commands that block only with a `BLOCK <milliseconds>` option before `STREAMS`, read from this index on. */
    private const array BLOCK_OPTION_FROM = ['XREAD' => 0, 'XREADGROUP' => 3];

    private const float MILLISECONDS_PER_SECOND = 1_000.0;

    /**
     * The block time in whole milliseconds, rounded up; 0 means no end; null
     * when the command does not block.
     */
    public function of(Command $command): ?int
    {
        $arguments = $command->arguments;

        if (isset(self::SECONDS_AT[$command->name])) {
            $at = self::SECONDS_AT[$command->name];

            $index = $at === -1 ? array_key_last($arguments) : $at;

            return self::seconds($index === null ? null : $arguments[$index] ?? null);
        }

        if (isset(self::MILLISECONDS_AT[$command->name])) {
            return self::milliseconds($arguments[self::MILLISECONDS_AT[$command->name]] ?? null);
        }

        if (isset(self::BLOCK_OPTION_FROM[$command->name])) {
            return self::option(array_slice(array: $command->words(), offset: self::BLOCK_OPTION_FROM[$command->name] + 1));
        }

        return null;
    }

    /**
     * The value after `BLOCK`, looked for before `STREAMS`, whose keys and
     * IDs may spell anything.
     *
     * @param list<string> $words the arguments as sent
     */
    private static function option(array $words): ?int
    {
        foreach ($words as $index => $word) {
            $token = strtoupper($word);
            if ($token === 'STREAMS') {
                return null;
            }

            if ($token === 'BLOCK') {
                return self::milliseconds($words[$index + 1] ?? null);
            }
        }

        return null;
    }

    /** A timeout in seconds, as an integer, a float or a decimal string. */
    private static function seconds(mixed $argument): ?int
    {
        $seconds = match (true) {
            is_float($argument) => $argument,
            is_int($argument), is_string($argument) && is_numeric($argument) => (float) $argument,
            default => null,
        };

        if ($seconds === null || !is_finite($seconds) || $seconds < 0) {
            return null;
        }

        return (int) ceil(min($seconds * self::MILLISECONDS_PER_SECOND, Deadline::LONGEST_MS));
    }

    /** A timeout in milliseconds, as an integer or a string of digits. */
    private static function milliseconds(mixed $argument): ?int
    {
        $milliseconds = match (true) {
            is_int($argument) => $argument,
            is_string($argument) && preg_match('/\A\d+\z/', $argument) === 1 => (int) $argument,
            default => null,
        };

        return $milliseconds === null || $milliseconds < 0 ? null : min($milliseconds, Deadline::LONGEST_MS);
    }
}
