<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

use DateTimeImmutable;
use KaririCode\Redis\Enum\Flush;
use KaririCode\Redis\Exception\RedisException;

/**
 * The typed commands about the server and the connection (ADR-026):
 * checking it answers, its clock, its report, its configuration, the size
 * of its database and of a key, and emptying databases. `DBSIZE`,
 * `FLUSHDB` and `FLUSHALL` reach every key of the database and are
 * refused under a key prefix (RD_4762). Each method reads one shape in
 * RESP2 and RESP3 (ADR-015).
 *
 * Preconditions: as each method states.
 *
 * Thread-safety: as the implementing client's.
 *
 * Side effects: network I/O; `flushDb()`, `flushAll()` and `configSet()`
 * change the server.
 *
 * Example:
 *     $client->ping();                                    // 'PONG'
 *     $client->info('server')['server']['redis_version']; // '8.12.2'
 *     $client->configGet('maxmemory*');                   // ['maxmemory' => '0', ...]
 *
 * References: redis.io "Server" and "Connection" commands; ADR-015;
 * ADR-026; SPEC-001 §8.1, §13.6.
 *
 * @api
 */
interface ServerCommands
{
    /**
     * `PING`: `PONG`, or the message given back.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function ping(?string $message = null): string;

    /**
     * `ECHO`: the message given back.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function echo(string $message): string;

    /**
     * `TIME`: the server's clock, to the microsecond, in UTC.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function time(): DateTimeImmutable;

    /**
     * `LASTSAVE`: when the last snapshot on disk succeeded, in UTC.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function lastSave(): DateTimeImmutable;

    /**
     * `DBSIZE`: the number of keys in the database.
     *
     * @throws RedisException CommandNotAllowedException under a key prefix
     *
     * @phpstan-impure
     */
    public function dbSize(): int;

    /**
     * `INFO`: the server's report, by section and field, each section's
     * name in lower case; the default sections when none is named.
     *
     * @return array<string, array<string, string>>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function info(string ...$sections): array;

    /**
     * `FLUSHDB`: deletes every key of the database, freeing their memory
     * as $flush says, or as the server's configuration does when null.
     *
     * @throws RedisException CommandNotAllowedException under a key prefix
     */
    public function flushDb(?Flush $flush = null): void;

    /**
     * `FLUSHALL`: deletes every key of every database.
     *
     * @throws RedisException CommandNotAllowedException under a key prefix
     */
    public function flushAll(?Flush $flush = null): void;

    /**
     * `CLIENT ID`: the connection's ID, which changes when the client
     * reconnects.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function clientId(): int;

    /**
     * `CLIENT GETNAME`: the connection's name, null when it has none.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function clientGetName(): ?string;

    /**
     * `CONFIG GET`: each parameter that matches a pattern, with its value.
     *
     * @return array<string, string>
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function configGet(string $pattern, string ...$patterns): array;

    /**
     * `CONFIG SET`: writes each parameter, all of them or none (Redis 7.0
     * for several at once).
     *
     * @param array<array-key, string> $parameters the values by parameter
     *
     * @throws RedisException ArgumentRefusedException when $parameters is empty
     */
    public function configSet(array $parameters): void;

    /**
     * `MEMORY USAGE`: the bytes the key and its value take, null when the
     * key is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function memoryUsage(string $key): ?int;

    /**
     * `OBJECT ENCODING`: how the server holds the key's value (`listpack`,
     * `hashtable`, ...), null when the key is missing.
     *
     * @throws RedisException
     *
     * @phpstan-impure
     */
    public function objectEncoding(string $key): ?string;
}
