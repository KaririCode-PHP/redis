<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Routing;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\Core\Routing\Merge;
use KaririCode\Redis\Core\Routing\Replies;
use KaririCode\Redis\Enum\FrameKind;
use KaririCode\Redis\Enum\ResponsePolicy;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The reply of a command from the replies of the nodes it went to (SPEC-001 §8.4). */
#[CoversClass(Replies::class)]
#[CoversClass(Merge::class)]
final class RepliesTest extends TestCase
{
    /** @return iterable<string, array{ResponsePolicy|null, list<mixed>, mixed}> */
    public static function aggregates(): iterable
    {
        yield 'all_succeeded: the first' => [ResponsePolicy::AllSucceeded, ['OK', 'OK'], 'OK'];
        yield 'agg_sum' => [ResponsePolicy::AggregateSum, [2, 3, 4], 9];
        yield 'agg_sum element by element' => [ResponsePolicy::AggregateSum, [[1, 2], [3, 4]], [4, 6]];
        yield 'agg_min' => [ResponsePolicy::AggregateMin, [3, 1, 2], 1];
        yield 'agg_max' => [ResponsePolicy::AggregateMax, [3, 1, 2], 3];
        yield 'agg_logical_and of integers' => [ResponsePolicy::AggregateLogicalAnd, [[1, 1, 0], [1, 0, 0]], [1, 0, 0]];
        yield 'agg_logical_or of integers' => [ResponsePolicy::AggregateLogicalOr, [[1, 0, 0], [0, 0, 1]], [1, 0, 1]];
        yield 'agg_logical_and of booleans' => [ResponsePolicy::AggregateLogicalAnd, [true, false], false];
        yield 'agg_logical_or of booleans' => [ResponsePolicy::AggregateLogicalOr, [false, true], true];
        yield 'arrays of different lengths fold whole' => [ResponsePolicy::AggregateMax, [[1], [1, 2]], [1, 2]];
        yield 'none: arrays joined in node order' => [null, [['a', 'b'], ['c']], ['a', 'b', 'c']];
        yield 'none: anything else, the first' => [null, ['OK', 'OK'], 'OK'];
    }

    /** @param list<mixed> $values */
    #[Test]
    #[DataProvider('aggregates')]
    public function aggregatesTheRepliesByTheResponsePolicy(?ResponsePolicy $policy, array $values, mixed $merged): void
    {
        [, $frame] = Merge::byPolicy(policy: $policy, command: 'X')->of(self::replies(...$values));

        self::assertSame($merged, $frame->value);
    }

    #[Test]
    public function anErrorStandsForTheCallWithTheNodeThatSaidIt(): void
    {
        $error = ErrorReply::parse('CLUSTERDOWN The cluster is down');
        $replies = self::replies(2, $error, 3);

        foreach ([ResponsePolicy::AllSucceeded, ResponsePolicy::AggregateSum, ResponsePolicy::Special, null] as $policy) {
            [$connection, $frame] = Replies::merged(policy: $policy, command: 'DBSIZE', replies: $replies);
            self::assertSame($error, $frame->value);
            self::assertSame('10.0.0.2:7000', $connection->node());
        }
    }

    #[Test]
    public function oneSucceededTakesTheFirstReplyThatIsNoErrorOrElseTheFirstError(): void
    {
        $first = ErrorReply::parse('ERR first');

        self::assertSame('OK', Replies::merged(policy: ResponsePolicy::OneSucceeded, command: 'X', replies: self::replies($first, 'OK'))[1]->value);
        self::assertSame($first, Replies::merged(policy: ResponsePolicy::OneSucceeded, command: 'X', replies: self::replies($first, ErrorReply::parse('ERR second')))[1]->value);
    }

    #[Test]
    public function aSpecialPolicyGivesEachNodesReplyByNode(): void
    {
        [, $frame] = Replies::merged(policy: ResponsePolicy::Special, command: 'INFO', replies: self::replies("# Server\r\n", "# Server\r\n"));

        self::assertSame(['10.0.0.1:7000' => "# Server\r\n", '10.0.0.2:7000' => "# Server\r\n"], $frame->value);
    }

    #[Test]
    public function randomKeyGivesAKeyOfANodeThatHasOne(): void
    {
        self::assertSame('cart:42', Replies::merged(policy: ResponsePolicy::Special, command: 'RANDOMKEY', replies: self::replies(null, 'cart:42', null))[1]->value);
        self::assertNull(Replies::merged(policy: ResponsePolicy::Special, command: 'RANDOMKEY', replies: self::replies(null, null))[1]->value);
    }

    #[Test]
    public function putsTheRepliesOfASplitCommandBackInTheOrderOfItsKeys(): void
    {
        [, $frame] = Merge::inKeyOrder([[1, 3], [0], [2]])->of(self::replies(['b', 'd'], ['a'], [null]));
        $error = ErrorReply::parse('WRONGTYPE Operation against a key holding the wrong kind of value');

        self::assertSame(['a', 'b', null, 'd'], $frame->value);
        self::assertSame($error, Replies::inKeyOrder(self::replies(['a'], $error), [[0], [1]])[1]->value);
    }

    #[Test]
    public function theOneReplyOfACommandSentToOneNodeIsItsReply(): void
    {
        $replies = self::replies('OK');

        self::assertSame($replies[0], Merge::one()->of($replies));
    }

    #[Test]
    public function aPageOfAScanNamesThePrimaryThatHasMoreOrTheNextOne(): void
    {
        $more = Merge::scanPage(slot: 0, next: 8192)->of(self::replies(['17', ['b']]))[1]->value;
        $next = Merge::scanPage(slot: 0, next: 8192)->of(self::replies(['0', ['c']]))[1]->value;
        $done = Merge::scanPage(slot: 8192, next: null)->of(self::replies(['0', ['a']]))[1]->value;
        $error = self::replies(ErrorReply::parse('ERR invalid cursor'));

        self::assertSame(['0-' . hash('crc32b', '10.0.0.1:7000') . '-17', ['b']], $more, 'the node that gave the cursor is part of it');
        self::assertSame(['8192-0', ['c']], $next);
        self::assertSame(['0', ['a']], $done);
        self::assertSame($error[0], Merge::scanPage(slot: 0, next: null)->of($error), 'an error goes on as it is');
    }

    /** @return list<array{Connection, Frame}> each value as a reply of a node of its own */
    private static function replies(mixed ...$values): array
    {
        $replies = [];
        foreach (array_values($values) as $index => $value) {
            $node = new Connection(new ClientConfig(Endpoint::tcp('10.0.0.' . ($index + 1), 7000)), static fn(): RecordedTransport => new RecordedTransport());
            $replies[] = [$node, new Frame($value, FrameKind::Reply)];
        }

        return $replies;
    }
}
