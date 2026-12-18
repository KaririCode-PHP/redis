<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Command;

use Generator;
use KaririCode\Redis\Contract\HashCommands;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\HashFields;

/**
 * The hash family of `HashCommands`, as `Client` runs it: each method
 * builds its command, runs it through `execute()` and reads the reply's one
 * documented shape with `ReplyShape`; `hscan()` runs one `HSCAN` per page
 * the loop asks for.
 *
 * Preconditions: the using class runs commands through its `execute()`
 * and reads replies with its `ReplyShape` `$shape`.
 *
 * Thread-safety: as the using client's.
 *
 * Side effects: network I/O.
 *
 * Example:
 *     $client->hset('user:7', ['name' => 'ana']); // 1
 *     $client->hmget('user:7', 'name', 'plan');   // ['ana', null]
 *
 * References: ADR-004; ADR-015; ADR-026; SPEC-001 §8.1; HashCommands.
 *
 * @internal
 *
 * @phpstan-require-implements HashCommands
 */
trait HashMethods
{
    #[\Override]
    public function hget(string $key, string $field): ?string
    {
        $hget = Command::of('HGET', $key, $field);

        return $this->shape->nullableText($hget, $this->execute($hget));
    }

    /** @param array<array-key, string> $fields */
    #[\Override]
    public function hset(string $key, array $fields): int
    {
        $words = [];
        foreach ($fields as $field => $value) {
            array_push($words, (string) $field, $value);
        }

        if ($words === []) {
            throw ArgumentRefusedException::noFieldToWrite('HSET');
        }

        $hset = Command::of('HSET', $key, ...$words);

        return $this->shape->integer($hset, $this->execute($hset));
    }

    #[\Override]
    public function hsetNx(string $key, string $field, string $value): bool
    {
        $hsetNx = Command::of('HSETNX', $key, $field, $value);

        return $this->shape->flag($hsetNx, $this->execute($hsetNx));
    }

    /** @return list<?string> */
    #[\Override]
    public function hmget(string $key, string $field, string ...$fields): array
    {
        $hmget = Command::of('HMGET', $key, $field, ...$fields);

        return $this->shape->nullableTexts($hmget, $this->execute($hmget));
    }

    #[\Override]
    public function hgetAll(string $key): HashFields
    {
        $hgetAll = Command::of('HGETALL', $key);

        return $this->shape->fields($hgetAll, $this->execute($hgetAll));
    }

    #[\Override]
    public function hdel(string $key, string $field, string ...$fields): int
    {
        $hdel = Command::of('HDEL', $key, $field, ...$fields);

        return $this->shape->integer($hdel, $this->execute($hdel));
    }

    #[\Override]
    public function hexists(string $key, string $field): bool
    {
        $hexists = Command::of('HEXISTS', $key, $field);

        return $this->shape->flag($hexists, $this->execute($hexists));
    }

    #[\Override]
    public function hlen(string $key): int
    {
        $hlen = Command::of('HLEN', $key);

        return $this->shape->integer($hlen, $this->execute($hlen));
    }

    /** @return list<string> */
    #[\Override]
    public function hkeys(string $key): array
    {
        $hkeys = Command::of('HKEYS', $key);

        return $this->shape->texts($hkeys, $this->execute($hkeys));
    }

    /** @return list<string> */
    #[\Override]
    public function hvals(string $key): array
    {
        $hvals = Command::of('HVALS', $key);

        return $this->shape->texts($hvals, $this->execute($hvals));
    }

    #[\Override]
    public function hincrBy(string $key, string $field, int $increment): int
    {
        $hincrBy = Command::of('HINCRBY', $key, $field, $increment);

        return $this->shape->integer($hincrBy, $this->execute($hincrBy));
    }

    #[\Override]
    public function hincrByFloat(string $key, string $field, float $increment): float
    {
        if (is_infinite($increment)) {
            throw ArgumentRefusedException::notFinite('HINCRBYFLOAT');
        }

        $hincrByFloat = Command::of('HINCRBYFLOAT', $key, $field, $increment);

        return $this->shape->number($hincrByFloat, $this->execute($hincrByFloat));
    }

    #[\Override]
    public function hstrlen(string $key, string $field): int
    {
        $hstrlen = Command::of('HSTRLEN', $key, $field);

        return $this->shape->integer($hstrlen, $this->execute($hstrlen));
    }

    /**
     * The arguments are checked here, at the call, before the first page
     * is asked for.
     *
     * @return Generator<string, string>
     */
    #[\Override]
    public function hscan(string $key, ?string $match = null, ?int $count = null): Generator
    {
        if ($count !== null && $count < 1) {
            throw ArgumentRefusedException::countBelowOne('HSCAN');
        }

        return $this->hscanned($key, [
            ...$match === null ? [] : ['MATCH', $match],
            ...$count === null ? [] : ['COUNT', $count],
        ]);
    }

    #[\Override]
    public function hrandField(string $key): ?string
    {
        $hrandField = Command::of('HRANDFIELD', $key);

        return $this->shape->nullableText($hrandField, $this->execute($hrandField));
    }

    /** @return list<string> */
    #[\Override]
    public function hrandFields(string $key, int $count, Distinct $distinct = Distinct::Yes): array
    {
        if ($count < 1) {
            throw ArgumentRefusedException::countBelowOne('HRANDFIELD');
        }

        $hrandField = Command::of('HRANDFIELD', $key, $distinct === Distinct::Yes ? $count : -$count);

        return $this->shape->texts($hrandField, $this->execute($hrandField));
    }

    /**
     * One `HSCAN` per page, from cursor 0 until the server returns 0.
     *
     * @param list<string|int> $options
     *
     * @return Generator<string, string>
     */
    private function hscanned(string $key, array $options): Generator
    {
        $cursor = '0';
        do {
            $hscan = Command::of('HSCAN', $key, $cursor, ...$options);
            [$cursor, $fields] = $this->shape->fieldsPage($hscan, $this->execute($hscan));
            yield from $fields;
        } while ($cursor !== '0');
    }
}
