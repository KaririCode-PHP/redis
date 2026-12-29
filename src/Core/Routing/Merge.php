<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Enum\FrameKind;
use KaririCode\Redis\Enum\ResponsePolicy;
use KaririCode\Redis\ValueObject\Frame;

/**
 * How the replies of the parts of one command make its reply in a cluster
 * (SPEC-001 §8.4): the one reply of a command sent to one node; the
 * replies of a fan-out or a split command by the response policy; those of
 * a split `MGET` in the order of its keys; the page of a scan, with the
 * cursor that names the next primary.
 *
 * Preconditions: the replies are those of the parts, in the order planned.
 *
 * Thread-safety: immutable; safe to share.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\Connection;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Routing\Merge;
 * use KaririCode\Redis\Enum\FrameKind;
 * use KaririCode\Redis\ValueObject\Endpoint;
 * use KaririCode\Redis\ValueObject\Frame;
 *
 * $node = new Connection(new ClientConfig(Endpoint::tcp('10.0.0.1', 7000)), static fn() => new RecordedTransport());
 * [, $page] = Merge::scanPage(slot: 0, next: 5461)->of([[$node, new Frame(['0', ['cart:42']], FrameKind::Reply)]]);
 *
 * assert($page->value === ['5461-0', ['cart:42']]);
 * ```
 *
 * References: ADR-011; SPEC-001 §8.4.
 *
 * @internal
 */
final readonly class Merge
{
    /**
     * @param list<non-empty-list<int>> $places the places of each part's keys among the command's keys
     */
    private function __construct(
        private string $how,
        private ?ResponsePolicy $policy = null,
        private string $command = '',
        private array $places = [],
        private int $slot = 0,
        private ?int $next = null,
    ) {}

    /** The one reply of a command sent to one node. */
    public static function one(): self
    {
        return new self('one');
    }

    /** The replies of the nodes, by the command's response policy. */
    public static function byPolicy(?ResponsePolicy $policy, string $command): self
    {
        return new self(how: 'policy', policy: $policy, command: $command);
    }

    /**
     * The replies of a split command, put back in the order of its keys.
     *
     * @param list<non-empty-list<int>> $places the places of each part's keys among the command's keys
     */
    public static function inKeyOrder(array $places): self
    {
        return new self(how: 'keys', places: $places);
    }

    /**
     * A page of a scan of the cluster, at the primary whose first slot is
     * $slot; $next is the first slot of the primary after it, null for the
     * last.
     */
    public static function scanPage(int $slot, ?int $next): self
    {
        return new self(how: 'scan', slot: $slot, next: $next);
    }

    /**
     * The reply of the command, with the connection that read it.
     *
     * @param list<array{Connection, Frame}> $replies the reply to each part, in the order planned
     *
     * @return array{Connection, Frame}
     */
    public function of(array $replies): array
    {
        return match ($this->how) {
            'policy' => Replies::merged(policy: $this->policy, command: $this->command, replies: $replies),
            'keys' => Replies::inKeyOrder($replies, $this->places),
            'scan' => $this->page($replies[0]),
            default => $replies[0],
        };
    }

    /**
     * The page with the cursor of the cluster: this primary's while it has
     * more, else the next primary's start, else "0".
     *
     * @param array{Connection, Frame} $reply
     *
     * @return array{Connection, Frame}
     */
    private function page(array $reply): array
    {
        $page = $reply[1]->value;
        if (!is_array($page) || !isset($page[0]) || !is_string($page[0])) {
            return $reply;
        }

        $cursor = match (true) {
            $page[0] !== '0' => ClusterScan::at(slot: $this->slot, node: $reply[0]->node(), cursor: $page[0])->text(),
            $this->next === null => '0',
            default => ClusterScan::from($this->next)->text(),
        };

        return [$reply[0], new Frame([$cursor, $page[1] ?? []], FrameKind::Reply)];
    }
}
