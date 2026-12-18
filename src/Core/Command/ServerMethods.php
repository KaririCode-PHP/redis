<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Command;

use DateTimeImmutable;
use KaririCode\Redis\Contract\ServerCommands;
use KaririCode\Redis\Enum\Flush;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\ValueObject\Command;

/**
 * The server family of `ServerCommands`, as `Client` runs it: each method
 * builds its command, runs it through `execute()` and reads the reply's
 * one documented shape with `ReplyShape`.
 *
 * Preconditions: the using class runs commands through its `execute()`
 * and reads replies with its `ReplyShape` `$shape`.
 *
 * Thread-safety: as the using client's.
 *
 * Side effects: network I/O; the flushes and `configSet()` change the
 * server.
 *
 * Example:
 *     $client->time()->format('U.u'); // the server's clock
 *     $client->dbSize();              // 42
 *
 * References: ADR-015; ADR-026; SPEC-001 §8.1; ServerCommands.
 *
 * @internal
 *
 * @phpstan-require-implements ServerCommands
 */
trait ServerMethods
{
    #[\Override]
    public function ping(?string $message = null): string
    {
        $ping = Command::of('PING', ...$message === null ? [] : [$message]);

        return $this->shape->text($ping, $this->execute($ping));
    }

    #[\Override]
    public function echo(string $message): string
    {
        $echo = Command::of('ECHO', $message);

        return $this->shape->text($echo, $this->execute($echo));
    }

    #[\Override]
    public function time(): DateTimeImmutable
    {
        $time = Command::of('TIME');

        return $this->shape->clock($time, $this->execute($time));
    }

    #[\Override]
    public function lastSave(): DateTimeImmutable
    {
        $lastSave = Command::of('LASTSAVE');

        return new DateTimeImmutable('@' . $this->shape->integer($lastSave, $this->execute($lastSave)));
    }

    #[\Override]
    public function dbSize(): int
    {
        $dbSize = Command::of('DBSIZE');

        return $this->shape->integer($dbSize, $this->execute($dbSize));
    }

    /** @return array<string, array<string, string>> */
    #[\Override]
    public function info(string ...$sections): array
    {
        $info = Command::of('INFO', ...$sections);

        return $this->shape->report($info, $this->execute($info));
    }

    #[\Override]
    public function flushDb(?Flush $flush = null): void
    {
        $flushDb = Command::of('FLUSHDB', ...self::freeing($flush));

        $this->shape->ok($flushDb, $this->execute($flushDb));
    }

    #[\Override]
    public function flushAll(?Flush $flush = null): void
    {
        $flushAll = Command::of('FLUSHALL', ...self::freeing($flush));

        $this->shape->ok($flushAll, $this->execute($flushAll));
    }

    #[\Override]
    public function clientId(): int
    {
        $clientId = Command::of('CLIENT', 'ID');

        return $this->shape->integer($clientId, $this->execute($clientId));
    }

    #[\Override]
    public function clientGetName(): ?string
    {
        $clientGetName = Command::of('CLIENT', 'GETNAME');

        return $this->shape->nullableText($clientGetName, $this->execute($clientGetName));
    }

    /** @return array<string, string> */
    #[\Override]
    public function configGet(string $pattern, string ...$patterns): array
    {
        $configGet = Command::of('CONFIG', 'GET', $pattern, ...$patterns);
        $parameters = [];
        foreach ($this->shape->fields($configGet, $this->execute($configGet)) as $name => $value) {
            $parameters[$name] = $value;
        }

        return $parameters;
    }

    /** @param array<array-key, string> $parameters */
    #[\Override]
    public function configSet(array $parameters): void
    {
        $words = [];
        foreach ($parameters as $name => $value) {
            array_push($words, (string) $name, $value);
        }

        if ($words === []) {
            throw ArgumentRefusedException::noParameterToWrite('CONFIG SET');
        }

        $configSet = Command::of('CONFIG', 'SET', ...$words);

        $this->shape->ok($configSet, $this->execute($configSet));
    }

    #[\Override]
    public function memoryUsage(string $key): ?int
    {
        $memoryUsage = Command::of('MEMORY', 'USAGE', $key);

        return $this->shape->nullableInteger($memoryUsage, $this->execute($memoryUsage));
    }

    #[\Override]
    public function objectEncoding(string $key): ?string
    {
        $objectEncoding = Command::of('OBJECT', 'ENCODING', $key);

        return $this->shape->nullableText($objectEncoding, $this->execute($objectEncoding));
    }

    /** @return list<string> */
    private static function freeing(?Flush $flush): array
    {
        return match ($flush) {
            null => [],
            Flush::Sync => ['SYNC'],
            Flush::Async => ['ASYNC'],
        };
    }
}
