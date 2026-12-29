<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

use Generator;
use KaririCode\Redis\Command\ExpireCondition;
use KaririCode\Redis\Command\Expiry;
use KaririCode\Redis\Command\FieldCondition;
use KaririCode\Redis\Enum\Distinct;
use KaririCode\Redis\Enum\ExpiryOutcome;
use KaririCode\Redis\Enum\PersistOutcome;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Expiration;
use KaririCode\Redis\ValueObject\HashFields;

/**
 * The typed commands of hashes (ADR-026): reading, writing, counting and
 * walking a hash's fields, and expiring each field on its own (Redis 7.4
 * and 8.0, Valkey 9.0 and 9.1, as each method states). Field names stay
 * strings where a reply holds several (`HashFields`, `hscan()`), since PHP
 * would keep the field `"7"` as the integer key 7 (ADR-004); per-field
 * replies come back one result per field, in the order asked, without
 * their integer codes (ADR-014). Each method reads one shape in RESP2 and
 * RESP3 (ADR-015).
 *
 * Preconditions: as each method states; a key prefix applies to the key,
 * never to field names (ADR-015).
 *
 * Thread-safety: as the implementing client's.
 *
 * Side effects: network I/O.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Contract\HashCommands;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "$3\r\nana\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client instanceof HashCommands && $client->hget('user:7', 'name') === 'ana');
 * $expected = new Encoder()->encode(Command::of('HGET', 'user:7', 'name'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "Hash" commands; ADR-004; ADR-014; ADR-015;
 * ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
interface HashCommands
{
    /**
     * `HGET`: the field's value, null when the field or the key is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hget(string $key, string $field): ?string;

    /**
     * `HSET`: writes every field and value; the number of fields added, not
     * counting those overwritten.
     *
     * @param array<array-key, string> $fields the values by field; a field PHP holds as an integer is sent as its decimal
     *
     * @throws RedisException ArgumentRefusedException when $fields is empty
     *
     * @phpstan-impure
     */
    public function hset(string $key, array $fields): int;

    /**
     * `HSETNX`: writes the field only when it does not exist; whether it was
     * written.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hsetNx(string $key, string $field, string $value): bool;

    /**
     * `HMGET`: the values of the fields in the order asked, null for each
     * field that is missing.
     *
     * @return list<?string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hmget(string $key, string $field, string ...$fields): array;

    /**
     * `HGETALL`: every field and value, none when the key is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hgetAll(string $key): HashFields;

    /**
     * `HDEL`: the number of fields deleted.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hdel(string $key, string $field, string ...$fields): int;

    /**
     * `HEXISTS`: whether the hash has the field.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hexists(string $key, string $field): bool;

    /**
     * `HLEN`: the number of fields, 0 when the key is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hlen(string $key): int;

    /**
     * `HKEYS`: every field's name.
     *
     * @return list<string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hkeys(string $key): array;

    /**
     * `HVALS`: every field's value.
     *
     * @return list<string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hvals(string $key): array;

    /**
     * `HINCRBY`: adds to the field's integer, from 0 when missing; the new
     * value.
     *
     * @throws RedisException WrongTypeException when the value is not an integer
     *
     * @phpstan-impure
     */
    public function hincrBy(string $key, string $field, int $increment): int;

    /**
     * `HINCRBYFLOAT`: adds to the field's number, from 0 when missing; the
     * new value.
     *
     * @throws RedisException ArgumentRefusedException for NaN or an infinity
     *
     * @phpstan-impure
     */
    public function hincrByFloat(string $key, string $field, float $increment): float;

    /**
     * `HSTRLEN`: the length in bytes of the field's value, 0 when missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hstrlen(string $key, string $field): int;

    /**
     * `HSCAN`, every page: each field that matches and its value, at least
     * once (a field may come twice while the hash changes), page by page as
     * the loop asks; each name a string.
     *
     * @param string|null $match a glob-style pattern on field names
     * @param int|null $count how much work each page does, a hint; the server's default when null
     *
     * @return Generator<string, string>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1, at the call
     *
     * @phpstan-impure
     */
    public function hscan(string $key, ?string $match = null, ?int $count = null): Generator;

    /**
     * `HRANDFIELD`: one field at random, null when the key is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hrandField(string $key): ?string;

    /**
     * `HRANDFIELD` with a count: up to $count distinct fields, or exactly
     * $count picks that may repeat a field with `Distinct::No`.
     *
     * @return list<string>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function hrandFields(string $key, int $count, Distinct $distinct = Distinct::Yes): array;

    /**
     * `HEXPIRE`: sets each field's expiry, $seconds from now; what it did
     * to each, in the order asked. 0 or less deletes the fields (Redis 7.4,
     * Valkey 9.0).
     *
     * @param array<array-key, string> $fields the fields' names, in order; the array's keys are not read
     *
     * @return list<ExpiryOutcome>
     *
     * @throws RedisException ArgumentRefusedException when $fields is empty
     *
     * @phpstan-impure
     */
    public function hexpire(string $key, int $seconds, array $fields, ?ExpireCondition $condition = null): array;

    /**
     * `HPEXPIRE`: as `hexpire()`, in milliseconds.
     *
     * @param array<array-key, string> $fields the fields' names, in order; the array's keys are not read
     *
     * @return list<ExpiryOutcome>
     *
     * @throws RedisException ArgumentRefusedException when $fields is empty
     *
     * @phpstan-impure
     */
    public function hpexpire(string $key, int $milliseconds, array $fields, ?ExpireCondition $condition = null): array;

    /**
     * `HEXPIREAT`: as `hexpire()`, until a Unix time in seconds.
     *
     * @param array<array-key, string> $fields the fields' names, in order; the array's keys are not read
     *
     * @return list<ExpiryOutcome>
     *
     * @throws RedisException ArgumentRefusedException when $fields is empty
     *
     * @phpstan-impure
     */
    public function hexpireAt(string $key, int $unixSeconds, array $fields, ?ExpireCondition $condition = null): array;

    /**
     * `HPEXPIREAT`: as `hexpire()`, until a Unix time in milliseconds.
     *
     * @param array<array-key, string> $fields the fields' names, in order; the array's keys are not read
     *
     * @return list<ExpiryOutcome>
     *
     * @throws RedisException ArgumentRefusedException when $fields is empty
     *
     * @phpstan-impure
     */
    public function hpexpireAt(string $key, int $unixMilliseconds, array $fields, ?ExpireCondition $condition = null): array;

    /**
     * `HTTL`: the seconds each field has left, in the order asked (Redis
     * 7.4, Valkey 9.0).
     *
     * @return list<Expiration>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function httl(string $key, string $field, string ...$fields): array;

    /**
     * `HPTTL`: the milliseconds each field has left.
     *
     * @return list<Expiration>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hpttl(string $key, string $field, string ...$fields): array;

    /**
     * `HEXPIRETIME`: the Unix time in seconds at which each field expires.
     *
     * @return list<Expiration>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hexpireTime(string $key, string $field, string ...$fields): array;

    /**
     * `HPEXPIRETIME`: the Unix time in milliseconds at which each field
     * expires.
     *
     * @return list<Expiration>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hpexpireTime(string $key, string $field, string ...$fields): array;

    /**
     * `HPERSIST`: removes each field's expiry; what it did to each, in the
     * order asked (Redis 7.4, Valkey 9.0).
     *
     * @return list<PersistOutcome>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hpersist(string $key, string $field, string ...$fields): array;

    /**
     * `HGETDEL`: the values of the fields, null for each missing one, and
     * deletes them (Redis 8.0, Valkey 9.1).
     *
     * @return list<?string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function hgetDel(string $key, string $field, string ...$fields): array;

    /**
     * `HGETEX`: the values of the fields, null for each missing one, and
     * sets or removes (`Expiry::persist()`) their expiry (Redis 8.0, Valkey
     * 9.0).
     *
     * @return list<?string>
     *
     * @throws RedisException ArgumentRefusedException for `Expiry::keepTtl()`, which `HGETEX` does not take
     *
     * @phpstan-impure
     */
    public function hgetEx(string $key, Expiry $expiry, string $field, string ...$fields): array;

    /**
     * `HSETEX`: writes every field and value with one expiry, or keeps each
     * field's (`Expiry::keepTtl()`); whether it wrote them, false when the
     * condition was not met (Redis 8.0, Valkey 9.0).
     *
     * @param array<array-key, string> $fields the values by field, as `hset()` takes them
     *
     * @throws RedisException ArgumentRefusedException when $fields is empty, or for `Expiry::persist()`, which `HSETEX` does not take
     *
     * @phpstan-impure
     */
    public function hsetEx(string $key, array $fields, ?Expiry $expiry = null, ?FieldCondition $condition = null): bool;
}
