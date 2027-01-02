<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use Closure;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Enum\FrameKind;
use KaririCode\Redis\Enum\ResponsePolicy;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;

/**
 * Merges the replies of the nodes a command went to into the one reply of
 * the call, by the command's response policy (SPEC-001 §8.4):
 * `one_succeeded` the first that is no error; `all_succeeded` an error if
 * any, else the first; `agg_logical_and`/`or`, `agg_min`/`max`/`sum` the
 * aggregate of the numbers, element by element for arrays; `special` a map
 * of each node's reply by node, or one non-nil reply at random for
 * `RANDOMKEY`; none, the arrays joined in node order, and the replies of
 * the keys of a split command in the order of its keys. An error stands for
 * the call with the connection that read it, which names the node.
 *
 * Preconditions: the replies are in node order, each with the connection
 * that read it.
 *
 * Thread-safety: no state; safe to share.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Connection\Connection;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Routing\Replies;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Enum\FrameKind;
 * use KaririCode\Redis\Enum\ResponsePolicy;
 * use KaririCode\Redis\ValueObject\Endpoint;
 * use KaririCode\Redis\ValueObject\Frame;
 *
 * $node = new Connection(new ClientConfig(Endpoint::tcp('10.0.0.1', 7000)), static fn() => new RecordedTransport());
 * [, $sum] = Replies::merged(ResponsePolicy::AggregateSum, 'DBSIZE', [[$node, new Frame(2, FrameKind::Reply)], [$node, new Frame(3, FrameKind::Reply)]]);
 *
 * assert($sum->value === 5);
 * ```
 *
 * References: ADR-011; SPEC-001 §8.4; redis.io "Redis command tips".
 *
 * @internal
 */
final readonly class Replies
{
    /**
     * The reply of the call from the replies of its nodes.
     *
     * @param list<array{Connection, Frame}> $replies
     *
     * @return array{Connection, Frame}
     */
    public static function merged(?ResponsePolicy $policy, string $command, array $replies): array
    {
        return match ($policy) {
            ResponsePolicy::OneSucceeded => self::firstSuccess($replies) ?? $replies[0],
            ResponsePolicy::Special => self::firstError($replies) ?? self::special($command, $replies),
            default => self::firstError($replies) ?? [$replies[0][0], new Frame(self::aggregate($policy, array_map(static fn(array $reply): mixed => $reply[1]->value, $replies)), FrameKind::Reply)],
        };
    }

    /**
     * The reply of a split command whose policy keeps the order of its
     * keys, as `MGET` (SPEC-001 §8.4): each part's array, put back at the
     * places of its keys.
     *
     * @param list<array{Connection, Frame}> $replies the reply to each part
     * @param list<non-empty-list<int>> $places the places of each part's keys among the command's keys
     *
     * @return array{Connection, Frame}
     */
    public static function inKeyOrder(array $replies, array $places): array
    {
        $error = self::firstError($replies);
        if ($error !== null) {
            return $error;
        }

        $values = [];
        foreach ($replies as $part => [, $frame]) {
            $values += array_combine($places[$part], is_array($frame->value) ? array_values($frame->value) : array_fill(start_index: 0, count: count($places[$part]), value: $frame->value));
        }

        ksort($values);

        return [$replies[0][0], new Frame(array_values($values), FrameKind::Reply)];
    }

    /**
     * The aggregate of the values: one value, or element by element for
     * arrays of one length; without a policy, arrays joined in node order.
     *
     * @param list<mixed> $values
     */
    private static function aggregate(?ResponsePolicy $policy, array $values): mixed
    {
        if ($policy === null) {
            return array_all($values, static fn(mixed $value): bool => is_array($value) && array_is_list($value)) ? array_merge(...array_map(static fn(mixed $value): array => (array) $value, $values)) : $values[0] ?? null;
        }

        $pair = match ($policy) {
            ResponsePolicy::AggregateLogicalAnd => self::both(...),
            ResponsePolicy::AggregateLogicalOr => self::either(...),
            ResponsePolicy::AggregateMin => static fn(mixed $left, mixed $right): mixed => min($left, $right),
            ResponsePolicy::AggregateMax => static fn(mixed $left, mixed $right): mixed => max($left, $right),
            ResponsePolicy::AggregateSum => static fn(mixed $left, mixed $right): mixed => is_int($left) && is_int($right) ? $left + $right : $left,
            default => null,
        };

        return $pair === null ? $values[0] ?? null : self::fold(pair: $pair, values: $values);
    }

    /** Logical AND of two replies: a boolean for booleans, else 1 or 0. */
    private static function both(mixed $left, mixed $right): bool|int
    {
        return is_bool($left) ? $left && (bool) $right : (int) ((bool) $left && (bool) $right);
    }

    /** Logical OR of two replies: a boolean for booleans, else 1 or 0. */
    private static function either(mixed $left, mixed $right): bool|int
    {
        return is_bool($left) ? $left || (bool) $right : (int) ((bool) $left || (bool) $right);
    }

    /**
     * $pair applied from the first value to the last, position by position
     * across arrays of one length.
     *
     * @param Closure(mixed, mixed): mixed $pair
     * @param list<mixed> $values
     */
    private static function fold(Closure $pair, array $values): mixed
    {
        $rest = array_slice(array: $values, offset: 1);
        $first = $values[0] ?? null;
        $lengths = array_unique(array_map(static fn(mixed $value): int => is_array($value) ? count($value) : -1, $values));
        if (count($lengths) !== 1 || !is_array($first)) {
            return array_reduce(array: $rest, callback: $pair, initial: $first);
        }

        return array_map(
            static fn(int|string $position): mixed => array_reduce(
                array: $rest,
                callback: static fn(mixed $carry, mixed $value): mixed => $pair($carry, is_array($value) ? $value[$position] ?? null : null),
                initial: $first[$position] ?? null,
            ),
            array_keys($first),
        );
    }

    /**
     * A command whose policy is its own: `RANDOMKEY` one key at random
     * from the nodes that have one; the others, each node's reply by node.
     *
     * @param list<array{Connection, Frame}> $replies
     *
     * @return array{Connection, Frame}
     */
    private static function special(string $command, array $replies): array
    {
        if ($command === 'RANDOMKEY') {
            $found = array_values(array_filter($replies, static fn(array $reply): bool => $reply[1]->value !== null));

            return $found === [] ? $replies[0] : $found[random_int(0, count($found) - 1)];
        }

        $byNode = array_combine(
            array_map(static fn(array $reply): string => $reply[0]->node(), $replies),
            array_map(static fn(array $reply): mixed => $reply[1]->value, $replies),
        );

        return [$replies[0][0], new Frame($byNode, FrameKind::Reply)];
    }

    /**
     * The first reply that is no error, or null when all are.
     *
     * @param list<array{Connection, Frame}> $replies
     *
     * @return array{Connection, Frame}|null
     */
    private static function firstSuccess(array $replies): ?array
    {
        foreach ($replies as $reply) {
            if (!$reply[1]->value instanceof ErrorReply) {
                return $reply;
            }
        }

        return null;
    }

    /**
     * The first reply that is an error, or null when none is.
     *
     * @param list<array{Connection, Frame}> $replies
     *
     * @return array{Connection, Frame}|null
     */
    private static function firstError(array $replies): ?array
    {
        foreach ($replies as $reply) {
            if ($reply[1]->value instanceof ErrorReply) {
                return $reply;
            }
        }

        return null;
    }
}
