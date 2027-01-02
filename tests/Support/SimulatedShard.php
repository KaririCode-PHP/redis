<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\ValueObject\Reply\ErrorReply;

/**
 * A primary, its replicas and the keys they hold, in the tests' simulated
 * servers: a promotion changes who is the primary, and a replica has every
 * write of its primary at once. It runs the few commands the tests read
 * back and answers `OK` to any other.
 */
final class SimulatedShard
{
    /** @var array<array-key, string> each key's value */
    public array $values = [];

    /** @var array<array-key, int> how many times each key was written, for `WATCH` */
    public array $writes = [];

    /** @param list<string> $replicas */
    public function __construct(
        public private(set) string $primary,
        public private(set) array $replicas,
    ) {}

    /** @return non-empty-list<string> the primary, then the replicas */
    public function nodes(): array
    {
        return [$this->primary, ...$this->replicas];
    }

    /** Makes $replica the primary; the old one becomes its replica. */
    public function promote(string $replica): void
    {
        $this->replicas = [...array_values(array_diff($this->replicas, [$replica])), $this->primary];
        $this->primary = $replica;
    }

    /** @param non-empty-list<string> $words */
    public function run(array $words): mixed
    {
        [$name, $key] = [$words[0], $words[1] ?? ''];

        return match ($name) {
            'SET' => $this->write(key: $key, value: $words[2] ?? '', reply: 'OK'),
            'MSET' => $this->writeAll(array_chunk(array: array_slice(array: $words, offset: 1), length: 2)),
            'INCR' => $this->increment($key),
            'DEL' => count(array_filter(array_slice(array: $words, offset: 1), $this->delete(...))),
            'GET' => $this->values[$key] ?? null,
            'MGET' => array_map(fn(string $each): ?string => $this->values[$each] ?? null, array_slice(array: $words, offset: 1)),
            'DBSIZE' => count($this->values),
            'SCAN' => ['0', array_map(strval(...), array_keys($this->values))],
            'LPOP' => ErrorReply::parse('WRONGTYPE Operation against a key holding the wrong kind of value'),
            default => 'OK',
        };
    }

    private function write(string $key, string $value, mixed $reply): mixed
    {
        $this->values[$key] = $value;
        $this->writes[$key] = ($this->writes[$key] ?? 0) + 1;

        return $reply;
    }

    /** @param list<list<string>> $pairs */
    private function writeAll(array $pairs): string
    {
        foreach ($pairs as $pair) {
            $this->write(key: $pair[0], value: $pair[1] ?? '', reply: 'OK');
        }

        return 'OK';
    }

    private function increment(string $key): mixed
    {
        $value = (int) ($this->values[$key] ?? '0') + 1;

        return $this->write(key: $key, value: (string) $value, reply: $value);
    }

    private function delete(string $key): bool
    {
        $existed = isset($this->values[$key]);
        unset($this->values[$key]);
        $this->writes[$key] = ($this->writes[$key] ?? 0) + 1;

        return $existed;
    }
}
