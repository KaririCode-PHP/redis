<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

use Generator;
use KaririCode\Redis\Command\ExpireCondition;
use KaririCode\Redis\Enum\Overwrite;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Expiration;

/**
 * The typed commands that work on keys of any type (ADR-026): deleting,
 * expiring, renaming, copying, finding. A key named twice counts twice
 * where the server counts so (`DEL a a`, `EXISTS a a`). `KEYS` and
 * `RANDOMKEY` reach every key of the database and are refused under a key
 * prefix (RD_4762); `scan()` stays inside it. Each method reads one shape
 * in RESP2 and RESP3 (ADR-015).
 *
 * Preconditions: as each method states; a key prefix applies to every key
 * (ADR-015).
 *
 * Thread-safety: as the implementing client's.
 *
 * Side effects: network I/O.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Contract\KeyCommands;
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", ":1\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client instanceof KeyCommands && $client->exists('cart:42') === 1);
 * $expected = new Encoder()->encode(Command::of('EXISTS', 'cart:42'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: redis.io "Generic" commands; ADR-014; ADR-015; ADR-026;
 * SPEC-001 §8.1, §13.6.
 *
 * @api
 */
interface KeyCommands
{
    /**
     * `DEL`: the number of keys deleted.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function del(string $key, string ...$keys): int;

    /**
     * `UNLINK`: deletes as `del()` does and frees the memory in the
     * background; the number of keys unlinked.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function unlink(string $key, string ...$keys): int;

    /**
     * `EXISTS`: how many of the keys exist.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function exists(string $key, string ...$keys): int;

    /**
     * `EXPIRE`: whether the expiry was set, false for a missing key or a
     * condition not met.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function expire(string $key, int $seconds, ?ExpireCondition $condition = null): bool;

    /**
     * `PEXPIRE`, in milliseconds.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function pexpire(string $key, int $milliseconds, ?ExpireCondition $condition = null): bool;

    /**
     * `EXPIREAT`, at a Unix time in seconds.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function expireAt(string $key, int $unixSeconds, ?ExpireCondition $condition = null): bool;

    /**
     * `PEXPIREAT`, at a Unix time in milliseconds.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function pexpireAt(string $key, int $unixMilliseconds, ?ExpireCondition $condition = null): bool;

    /**
     * `TTL`: the seconds left.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function ttl(string $key): Expiration;

    /**
     * `PTTL`: the milliseconds left.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function pttl(string $key): Expiration;

    /**
     * `EXPIRETIME`: the Unix time, in seconds, the key expires at.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function expireTime(string $key): Expiration;

    /**
     * `PEXPIRETIME`: the Unix time, in milliseconds, the key expires at.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function pexpireTime(string $key): Expiration;

    /**
     * `PERSIST`: whether an expiry was removed.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function persist(string $key): bool;

    /**
     * `TYPE`: the type of the value (`string`, `list`, `set`, `zset`,
     * `hash`, `stream`, or a module's), null for a missing key.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function type(string $key): ?string;

    /**
     * `RENAME`: replaces any value at $newKey.
     *
     * @throws RedisException
     */
    public function rename(string $key, string $newKey): void;

    /**
     * `RENAMENX`: whether the key was renamed, false when $newKey exists.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function renameNx(string $key, string $newKey): bool;

    /**
     * `COPY`: whether the value was copied, to another database when one is
     * given; false when the destination exists and may not be replaced.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function copy(string $source, string $destination, ?int $database = null, Overwrite $overwrite = Overwrite::No): bool;

    /**
     * `TOUCH`: how many of the keys exist; their last access time becomes
     * now.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function touch(string $key, string ...$keys): int;

    /**
     * `SCAN`, every page: each key that matches, at least once (a key may
     * come twice while the keyspace changes), page by page as the loop
     * asks.
     *
     * @param string|null $match a glob-style pattern; under a key prefix, a pattern after the prefix
     * @param int|null $count how much work each page does, a hint; the server's default when null
     * @param string|null $type only keys whose value has this type
     *
     * @return Generator<int, string>
     *
     * @throws RedisException ArgumentRefusedException for a count below 1
     *
     * @phpstan-impure
     */
    public function scan(?string $match = null, ?int $count = null, ?string $type = null): Generator;

    /**
     * `KEYS`: every key that matches, at once; the server blocks while it
     * looks, so `scan()` suits a large database better.
     *
     * @return list<string>
     *
     * @throws RedisException CommandNotAllowedException under a key prefix
     *
     * @phpstan-impure
     */
    public function keys(string $pattern): array;

    /**
     * `RANDOMKEY`: a key, null for an empty database.
     *
     * @throws RedisException CommandNotAllowedException under a key prefix
     *
     * @phpstan-impure
     */
    public function randomKey(): ?string;
}
