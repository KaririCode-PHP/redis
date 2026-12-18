<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Command\SetCondition;
use KaririCode\Redis\Exception\RedisException;

/**
 * The typed commands of the string family (ADR-026): values are strings and
 * counters integers or floats, a missing value is null (ADR-014), and each
 * method reads one shape in RESP2 and RESP3 (ADR-015). Arguments are
 * checked before sending (RD_4760). The conditional writes of Redis 8.4
 * (`IFEQ` and its kin) are ADR-019's; `GETSET`, `SETNX`, `SETEX`, `PSETEX`
 * and `SUBSTR`, which the server documents as deprecated, are `set()`,
 * `swap()` and `getRange()`.
 *
 * Preconditions: as each method states; a key prefix applies to every key
 * (ADR-015).
 *
 * Thread-safety: as the implementing client's.
 *
 * Side effects: network I/O.
 *
 * Example:
 *     $client->set('session:42', $payload, Expiry::seconds(1_800));
 *     $client->set('lock:job-7', 'worker-3', Expiry::seconds(30), SetCondition::ifAbsent()); // false when held
 *     $client->incrBy('visits', 5);
 *     [$a, $b] = $client->mget('a', 'b'); // null for a missing key
 *
 * References: redis.io "Strings" commands; ADR-014; ADR-015; ADR-026;
 * SPEC-001 §8.1.
 *
 * @api
 */
interface StringCommands
{
    /**
     * `GET`: the value of $key, null when it does not exist.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function get(string $key): ?string;

    /**
     * `SET`: writes $value, with an expiry and a condition; false when the
     * condition was not met.
     *
     * @throws RedisException ArgumentRefusedException for `Expiry::persist()`, which is GETEX's
     *
     * @phpstan-impure
     */
    public function set(string $key, string $value, ?Expiry $expiry = null, ?SetCondition $condition = null): bool;

    /**
     * `SET ... GET`: writes $value as `set()` does and returns the value it
     * replaced, null when the key did not exist. A condition that is not met
     * writes nothing and still returns the current value.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function swap(string $key, string $value, ?Expiry $expiry = null, ?SetCondition $condition = null): ?string;

    /**
     * `GETDEL`: the value of $key, which is then deleted; null when it did
     * not exist.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function getDel(string $key): ?string;

    /**
     * `GETEX`: the value of $key, whose expiry becomes $expiry; null when it
     * does not exist.
     *
     * @throws RedisException ArgumentRefusedException for `Expiry::keepTtl()`, which is SET's
     *
     * @phpstan-impure
     */
    public function getEx(string $key, Expiry $expiry): ?string;

    /**
     * `GETRANGE`: the bytes from $start to $end, both included; negative
     * offsets count from the end. An empty string for a missing key.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function getRange(string $key, int $start, int $end): string;

    /**
     * `SETRANGE`: overwrites from $offset, padding with zero bytes; the
     * string's length after. The name, a setter's that returns a value, is
     * the protocol's: Redis's `SETRANGE` command imposes it (E-089).
     *
     * @throws RedisException ArgumentRefusedException for a negative offset
     *
     * @phpstan-impure
     */
    public function setRange(string $key, int $offset, string $value): int;

    /**
     * `APPEND`: the string's length after.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function append(string $key, string $value): int;

    /**
     * `STRLEN`: the value's length in bytes, 0 for a missing key.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function strlen(string $key): int;

    /**
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function incr(string $key): int;

    /**
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function incrBy(string $key, int $increment): int;

    /**
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function decr(string $key): int;

    /**
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function decrBy(string $key, int $decrement): int;

    /**
     * `INCRBYFLOAT`: the value after.
     *
     * @throws RedisException ArgumentRefusedException for an infinite or NaN increment
     *
     * @phpstan-impure
     */
    public function incrByFloat(string $key, float $increment): float;

    /**
     * `MGET`: the value of each key, in order, null for a missing one.
     *
     * @return list<?string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function mget(string $key, string ...$keys): array;

    /**
     * `MSET`: writes every key and value at once.
     *
     * @param array<array-key, string> $values the values by key; a key PHP holds as an integer is sent as its decimal
     *
     * @throws RedisException ArgumentRefusedException when $values is empty
     */
    public function mset(array $values): void;

    /**
     * `MSETNX`: writes every key and value, or none when any key exists.
     *
     * @param array<array-key, string> $values as `mset()` takes them
     *
     * @throws RedisException ArgumentRefusedException when $values is empty
     *
     * @phpstan-impure
     */
    public function msetNx(array $values): bool;
}
