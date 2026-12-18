<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Command;

use Generator;
use KaririCode\Redis\Command\ExpireCondition;
use KaririCode\Redis\Contract\KeyCommands;
use KaririCode\Redis\Enum\Overwrite;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Expiration;

/**
 * The generic key family of `KeyCommands`, as `Client` runs it: each method
 * builds its command, runs it through `execute()` and reads the reply's one
 * documented shape with `ReplyShape`; `scan()` runs one `SCAN` per page the
 * loop asks for.
 *
 * Preconditions: the using class runs commands through its `execute()`
 * and reads replies with its `ReplyShape` `$shape`.
 *
 * Thread-safety: as the using client's.
 *
 * Side effects: network I/O.
 *
 * Example:
 *     $client->del('a', 'b');    // 2
 *     $client->ttl('a')->keyExists; // false
 *
 * References: ADR-014; ADR-015; ADR-026; SPEC-001 §8.1; KeyCommands.
 *
 * @internal
 *
 * @phpstan-require-implements KeyCommands
 */
trait KeyMethods
{
    #[\Override]
    public function del(string $key, string ...$keys): int
    {
        $del = Command::of('DEL', $key, ...$keys);

        return $this->shape->integer($del, $this->execute($del));
    }

    #[\Override]
    public function unlink(string $key, string ...$keys): int
    {
        $unlink = Command::of('UNLINK', $key, ...$keys);

        return $this->shape->integer($unlink, $this->execute($unlink));
    }

    #[\Override]
    public function exists(string $key, string ...$keys): int
    {
        $exists = Command::of('EXISTS', $key, ...$keys);

        return $this->shape->integer($exists, $this->execute($exists));
    }

    #[\Override]
    public function expire(string $key, int $seconds, ?ExpireCondition $condition = null): bool
    {
        return $this->expiring(Command::of('EXPIRE', $key, $seconds, ...$condition?->words() ?? []));
    }

    #[\Override]
    public function pexpire(string $key, int $milliseconds, ?ExpireCondition $condition = null): bool
    {
        return $this->expiring(Command::of('PEXPIRE', $key, $milliseconds, ...$condition?->words() ?? []));
    }

    #[\Override]
    public function expireAt(string $key, int $unixSeconds, ?ExpireCondition $condition = null): bool
    {
        return $this->expiring(Command::of('EXPIREAT', $key, $unixSeconds, ...$condition?->words() ?? []));
    }

    #[\Override]
    public function pexpireAt(string $key, int $unixMilliseconds, ?ExpireCondition $condition = null): bool
    {
        return $this->expiring(Command::of('PEXPIREAT', $key, $unixMilliseconds, ...$condition?->words() ?? []));
    }

    #[\Override]
    public function ttl(string $key): Expiration
    {
        return $this->expiration(Command::of('TTL', $key));
    }

    #[\Override]
    public function pttl(string $key): Expiration
    {
        return $this->expiration(Command::of('PTTL', $key));
    }

    #[\Override]
    public function expireTime(string $key): Expiration
    {
        return $this->expiration(Command::of('EXPIRETIME', $key));
    }

    #[\Override]
    public function pexpireTime(string $key): Expiration
    {
        return $this->expiration(Command::of('PEXPIRETIME', $key));
    }

    #[\Override]
    public function persist(string $key): bool
    {
        $persist = Command::of('PERSIST', $key);

        return $this->shape->flag($persist, $this->execute($persist));
    }

    #[\Override]
    public function type(string $key): ?string
    {
        $type = Command::of('TYPE', $key);
        $name = $this->shape->text($type, $this->execute($type));

        return $name === 'none' ? null : $name;
    }

    #[\Override]
    public function rename(string $key, string $newKey): void
    {
        $rename = Command::of('RENAME', $key, $newKey);

        $this->shape->ok($rename, $this->execute($rename));
    }

    #[\Override]
    public function renameNx(string $key, string $newKey): bool
    {
        $renameNx = Command::of('RENAMENX', $key, $newKey);

        return $this->shape->flag($renameNx, $this->execute($renameNx));
    }

    #[\Override]
    public function copy(string $source, string $destination, ?int $database = null, Overwrite $overwrite = Overwrite::No): bool
    {
        if ($database !== null && $database < 0) {
            throw ArgumentRefusedException::databaseBelowZero('COPY');
        }

        $into = $database === null ? [] : ['DB', $database];
        $replace = $overwrite === Overwrite::Yes ? ['REPLACE'] : [];
        $copy = Command::of('COPY', $source, $destination, ...[...$into, ...$replace]);

        return $this->shape->flag($copy, $this->execute($copy));
    }

    #[\Override]
    public function touch(string $key, string ...$keys): int
    {
        $touch = Command::of('TOUCH', $key, ...$keys);

        return $this->shape->integer($touch, $this->execute($touch));
    }

    /**
     * The arguments are checked here, at the call, before the first page
     * is asked for.
     *
     * @return Generator<int, string>
     */
    #[\Override]
    public function scan(?string $match = null, ?int $count = null, ?string $type = null): Generator
    {
        if ($count !== null && $count < 1) {
            throw ArgumentRefusedException::countBelowOne('SCAN');
        }

        return $this->scanned([
            ...$match === null ? [] : ['MATCH', $match],
            ...$count === null ? [] : ['COUNT', $count],
            ...$type === null ? [] : ['TYPE', $type],
        ]);
    }

    /** @return list<string> */
    #[\Override]
    public function keys(string $pattern): array
    {
        $keys = Command::of('KEYS', $pattern);

        return $this->shape->texts($keys, $this->execute($keys));
    }

    #[\Override]
    public function randomKey(): ?string
    {
        $randomKey = Command::of('RANDOMKEY');

        return $this->shape->nullableText($randomKey, $this->execute($randomKey));
    }

    /** Whether an `EXPIRE` of any form set the expiry. */
    private function expiring(Command $expire): bool
    {
        return $this->shape->flag($expire, $this->execute($expire));
    }

    /**
     * One `SCAN` per page, from cursor 0 until the server returns 0.
     *
     * @param list<string|int> $options
     *
     * @return Generator<int, string>
     */
    private function scanned(array $options): Generator
    {
        $cursor = '0';
        do {
            $scan = Command::of('SCAN', $cursor, ...$options);
            [$cursor, $keys] = $this->shape->page($scan, $this->execute($scan));
            foreach ($keys as $key) {
                yield $key;
            }
        } while ($cursor !== '0');
    }

    /** What a `TTL` of any form says, without its sentinels. */
    private function expiration(Command $ttl): Expiration
    {
        return Expiration::fromReply($this->shape->integer($ttl, $this->execute($ttl)));
    }
}
