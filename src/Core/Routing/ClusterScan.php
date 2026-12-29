<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

/**
 * A place in a scan of the cluster (SPEC-001 §8.4): the first slot of the
 * primary being scanned, the node that gave the last cursor, and that
 * cursor. As text, `<first slot>-0` starts at a primary, and `<first
 * slot>-<node>-<cursor>` goes on, the node being the CRC-32 of its address
 * in hex.
 *
 * A server's cursor is a place in the hash table of the process that gave
 * it, and another node of the same shard orders its keys differently. After
 * a failover the scan of that primary therefore starts again: it repeats
 * keys, which `SCAN` allows, rather than miss any.
 *
 * Preconditions: none; a text of another form reads as no place.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Routing\ClusterScan;
 *
 * $cursor = ClusterScan::at(slot: 5461, node: '10.0.0.2:7000', cursor: '17')->text();
 * assert(ClusterScan::parse($cursor)?->cursorFor('10.0.0.2:7000') === '17');
 * assert(ClusterScan::parse($cursor)?->cursorFor('10.0.0.3:7000') === '0');
 * ```
 *
 * References: ADR-011; SPEC-001 §8.4; redis.io "SCAN", "Scan guarantees".
 *
 * @internal
 */
final readonly class ClusterScan
{
    private const string CURSOR = '/\A(?<slot>[0-9]{1,5})-(?:0|(?<node>[0-9a-f]{8})-(?<cursor>[0-9]{1,20}))\z/';

    private function __construct(
        public int $slot,
        private string $node,
        private string $cursor,
    ) {}

    /** The start of the primary whose first slot is $slot. */
    public static function from(int $slot): self
    {
        return new self(slot: $slot, node: '', cursor: '0');
    }

    /** The place $cursor, given by $node, leaves the scan of the primary whose first slot is $slot. */
    public static function at(int $slot, string $node, string $cursor): self
    {
        return new self(slot: $slot, node: self::mark($node), cursor: $cursor);
    }

    /** The place a cursor names; null for a text the client did not return. */
    public static function parse(string $text): ?self
    {
        // The backslash is needed: without it, the tracing JIT of PHP before 8.4.29 and 8.5.14 loses $match (php-src GH-25359).
        if (\preg_match(pattern: self::CURSOR, subject: $text, matches: $match) !== 1) {
            return null;
        }

        return new self(slot: (int) $match['slot'], node: $match['node'] ?? '', cursor: $match['cursor'] ?? '0');
    }

    /** The cursor the client returns for this place. */
    public function text(): string
    {
        return $this->node === '' ? $this->slot . '-0' : $this->slot . '-' . $this->node . '-' . $this->cursor;
    }

    /** The cursor to send $node: the one it gave, or "0" when another node gave it. */
    public function cursorFor(string $node): string
    {
        return $this->node === self::mark($node) ? $this->cursor : '0';
    }

    private static function mark(string $node): string
    {
        return hash('crc32b', $node);
    }
}
