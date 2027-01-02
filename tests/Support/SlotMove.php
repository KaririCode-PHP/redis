<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use RuntimeException;

/**
 * A slot of a real cluster that moves key by key from one primary to
 * another, by the commands `redis-cli --cluster reshard` sends, so a test
 * runs a client at each moment of the move.
 */
final readonly class SlotMove
{
    public function __construct(
        private ClusterNodes $cluster,
        private int $slot,
        public string $source,
        public string $target,
    ) {}

    /** From here on the source answers `ASK` for a key it no longer has, and the target takes it after `ASKING`. */
    public function start(): void
    {
        $this->order($this->target, 'CLUSTER', 'SETSLOT', $this->slot, 'IMPORTING', $this->cluster->idOf($this->source));
        $this->order($this->source, 'CLUSTER', 'SETSLOT', $this->slot, 'MIGRATING', $this->cluster->idOf($this->target));
    }

    /** Moves keys of the slot to the target; one the source does not have is no failure. */
    public function carry(string ...$keys): void
    {
        [$host, $port] = explode(':', $this->target);
        $this->order($this->source, 'MIGRATE', $host, $port, '', 0, 5_000, 'KEYS', ...array_values($keys));
    }

    /** Gives the slot to the target, which has all its keys: the source answers `MOVED` from then on. */
    public function finish(): void
    {
        $owner = $this->cluster->idOf($this->target);
        $this->order($this->target, 'CLUSTER', 'SETSLOT', $this->slot, 'NODE', $owner);
        $this->order($this->source, 'CLUSTER', 'SETSLOT', $this->slot, 'NODE', $owner);
    }

    /** The move that puts the slot back. */
    public function back(): self
    {
        return new self(cluster: $this->cluster, slot: $this->slot, source: $this->target, target: $this->source);
    }

    private function order(string $node, string|int ...$words): void
    {
        $reply = $this->cluster->call($node, ...$words);
        if (!in_array($reply, ['OK', 'NOKEY'], true)) {
            throw new RuntimeException($node . ' refused ' . implode(' ', $words) . ': ' . ($reply instanceof ErrorReply ? $reply->message : get_debug_type($reply)));
        }
    }
}
