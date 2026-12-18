<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Command;

use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Command\SetCondition;
use KaririCode\Redis\Contract\StringCommands;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;

/**
 * The string family of `StringCommands`, as `Client` runs it: each method
 * builds its command, runs it through `execute()` (deadline, retries, key
 * prefix) and reads the reply's one documented shape with `ReplyShape`.
 *
 * Preconditions: the using class runs commands through its `execute()`
 * and reads replies with its `ReplyShape` `$shape`.
 *
 * Thread-safety: as the using client's.
 *
 * Side effects: network I/O.
 *
 * Example:
 *     $client->set('greeting', 'hello', Expiry::seconds(60)); // true
 *     $client->get('greeting');                                // 'hello'
 *
 * References: ADR-014; ADR-015; ADR-026; SPEC-001 §8.1; StringCommands.
 *
 * @internal
 *
 * @phpstan-require-implements StringCommands
 */
trait StringMethods
{
    #[\Override]
    public function get(string $key): ?string
    {
        $get = Command::of('GET', $key);

        return $this->shape->nullableText($get, $this->execute($get));
    }

    #[\Override]
    public function set(string $key, string $value, ?Expiry $expiry = null, ?SetCondition $condition = null): bool
    {
        $set = Command::of('SET', $key, $value, ...self::wordsOfSet(expiry: $expiry, condition: $condition));

        return $this->shape->written($set, $this->execute($set));
    }

    #[\Override]
    public function swap(string $key, string $value, ?Expiry $expiry = null, ?SetCondition $condition = null): ?string
    {
        $set = Command::of('SET', $key, $value, ...[...self::wordsOfSet(expiry: $expiry, condition: $condition), 'GET']);

        return $this->shape->nullableText($set, $this->execute($set));
    }

    #[\Override]
    public function getDel(string $key): ?string
    {
        $getDel = Command::of('GETDEL', $key);

        return $this->shape->nullableText($getDel, $this->execute($getDel));
    }

    #[\Override]
    public function getEx(string $key, Expiry $expiry): ?string
    {
        if ($expiry->keepsTtl()) {
            throw ArgumentRefusedException::expiryOfAnotherCommand('GETEX');
        }

        $getEx = Command::of('GETEX', $key, ...$expiry->words());

        return $this->shape->nullableText($getEx, $this->execute($getEx));
    }

    #[\Override]
    public function getRange(string $key, int $start, int $end): string
    {
        $getRange = Command::of('GETRANGE', $key, $start, $end);

        return $this->shape->text($getRange, $this->execute($getRange));
    }

    #[\Override]
    public function setRange(string $key, int $offset, string $value): int
    {
        if ($offset < 0) {
            throw ArgumentRefusedException::negativeOffset('SETRANGE');
        }

        $setRange = Command::of('SETRANGE', $key, $offset, $value);

        return $this->shape->integer($setRange, $this->execute($setRange));
    }

    #[\Override]
    public function append(string $key, string $value): int
    {
        $append = Command::of('APPEND', $key, $value);

        return $this->shape->integer($append, $this->execute($append));
    }

    #[\Override]
    public function strlen(string $key): int
    {
        $strlen = Command::of('STRLEN', $key);

        return $this->shape->integer($strlen, $this->execute($strlen));
    }

    #[\Override]
    public function incr(string $key): int
    {
        $incr = Command::of('INCR', $key);

        return $this->shape->integer($incr, $this->execute($incr));
    }

    #[\Override]
    public function incrBy(string $key, int $increment): int
    {
        $incrBy = Command::of('INCRBY', $key, $increment);

        return $this->shape->integer($incrBy, $this->execute($incrBy));
    }

    #[\Override]
    public function decr(string $key): int
    {
        $decr = Command::of('DECR', $key);

        return $this->shape->integer($decr, $this->execute($decr));
    }

    #[\Override]
    public function decrBy(string $key, int $decrement): int
    {
        $decrBy = Command::of('DECRBY', $key, $decrement);

        return $this->shape->integer($decrBy, $this->execute($decrBy));
    }

    #[\Override]
    public function incrByFloat(string $key, float $increment): float
    {
        if (is_infinite($increment)) {
            throw ArgumentRefusedException::notFinite('INCRBYFLOAT');
        }

        $incrByFloat = Command::of('INCRBYFLOAT', $key, $increment);

        return $this->shape->number($incrByFloat, $this->execute($incrByFloat));
    }

    /** @return list<?string> */
    #[\Override]
    public function mget(string $key, string ...$keys): array
    {
        $mget = Command::of('MGET', $key, ...$keys);

        return $this->shape->nullableTexts($mget, $this->execute($mget));
    }

    /** @param array<array-key, string> $values */
    #[\Override]
    public function mset(array $values): void
    {
        $mset = Command::of('MSET', ...self::pairs(command: 'MSET', values: $values));

        $this->shape->ok($mset, $this->execute($mset));
    }

    /** @param array<array-key, string> $values */
    #[\Override]
    public function msetNx(array $values): bool
    {
        $msetNx = Command::of('MSETNX', ...self::pairs(command: 'MSETNX', values: $values));

        return $this->shape->flag($msetNx, $this->execute($msetNx));
    }

    /**
     * The words of `SET`'s condition and expiry, in the order of its
     * argument schema.
     *
     * @return list<string>
     *
     * @throws ArgumentRefusedException for `Expiry::persist()`
     */
    private static function wordsOfSet(?Expiry $expiry, ?SetCondition $condition): array
    {
        if ($expiry !== null && $expiry->persists()) {
            throw ArgumentRefusedException::expiryOfAnotherCommand('SET');
        }

        $when = $condition === null ? [] : $condition->words();
        $until = $expiry === null ? [] : $expiry->words();

        return [...$when, ...$until];
    }

    /**
     * Each key followed by its value.
     *
     * @param array<array-key, string> $values
     *
     * @return non-empty-list<string>
     *
     * @throws ArgumentRefusedException when $values is empty
     */
    private static function pairs(string $command, array $values): array
    {
        $words = [];
        foreach ($values as $key => $value) {
            array_push($words, (string) $key, $value);
        }

        if ($words === []) {
            throw ArgumentRefusedException::nothingToWrite($command);
        }

        return $words;
    }
}
