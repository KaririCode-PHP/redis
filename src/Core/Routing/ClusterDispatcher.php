<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\RequestPolicy;
use KaririCode\Redis\Enum\ResponsePolicy;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\KeysSpanSlotsException;
use KaririCode\Redis\Exception\KeysUnknownException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\PartialClusterExchangeException;
use KaririCode\Redis\Exception\RedirectLimitExceededException;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use Throwable;

/**
 * Sends commands to the nodes of a cluster by the policies of SPEC-001
 * §8.4 and ADR-011: a command with keys to the primary of their slot; a
 * `multi_shard` command whose keys span slots split by slot; an
 * `all_shards` command to every primary and an `all_nodes` one to every
 * node, their replies merged by the response policy; `SCAN` to one primary
 * after another, its cursor naming the primary; any other command of the
 * policy `special`, refused; any other command without keys, to a primary
 * at random. Every node's commands are written before any reply is read,
 * and a `MOVED` or `ASK` sends again only the command that got it, up to
 * five times (§7.3).
 *
 * Preconditions: the commands are checked and carry the key prefix.
 *
 * Thread-safety: holds no state of its own; its router holds the map and
 * the connections. One per client.
 *
 * Side effects: network I/O, through the router's connections.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Configuration\ClusterSeeds;
 * use KaririCode\Redis\Core\Connection\Attempt;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Routing\ClusterDispatcher;
 * use KaririCode\Redis\Core\Routing\ClusterRouter;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Deadline;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $shards = "*1\r\n%2\r\n+slots\r\n*2\r\n:0\r\n:16383\r\n+nodes\r\n*1\r\n%3\r\n+endpoint\r\n+10.0.0.1\r\n+port\r\n:7000\r\n+role\r\n+master\r\n";
 * $socket = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", $shards, "+OK\r\n"]);
 * $config = new ClientConfig(new ClusterSeeds([Endpoint::tcp('10.0.0.1', 7000)]));
 * $dispatcher = new ClusterDispatcher(new ClusterRouter($config, static fn() => $socket));
 *
 * [[$connection, $reply]] = $dispatcher->exchange([Command::of('SET', 'cart:42', 'ana')], Deadline::in(1_000), [], new Attempt());
 * assert($reply->value === 'OK' && $connection->node() === '10.0.0.1:7000');
 * ```
 *
 * References: ADR-011; SPEC-001 §7.3, §8.2, §8.3, §8.4; redis.io "Redis
 * cluster specification", "Redis command tips".
 *
 * @internal
 */
final readonly class ClusterDispatcher
{
    /** The redirects one command follows before RD_4700 (SPEC-001 §7.3). */
    private const int MOST_REDIRECTS = 5;

    /** The cursor of a scan of the cluster: the first slot of the primary, and that primary's cursor. */
    private const string CURSOR = '/\A([0-9]{1,5})-([0-9]{1,20})\z/';

    public function __construct(
        private ClusterRouter $router,
        private CommandCatalog $catalog = new CommandCatalog(),
        private SlotFinder $slots = new SlotFinder(),
    ) {}

    /**
     * Sends the commands where their policies say, every node's commands
     * written before any reply is read, and returns, for each command, the
     * reply that stands for it and the connection that read it.
     *
     * @param non-empty-list<Command> $commands
     * @param array<int, int|null> $readBudgets the read budget of the reply to the command at a position, as
     *                                          Connection::exchange() takes them
     *
     * @return list<array{Connection, Frame}>
     *
     * @throws KeysSpanSlotsException|KeysUnknownException|CommandNotAllowedException|ArgumentRefusedException before anything is sent
     * @throws RedirectLimitExceededException at a command's sixth redirect
     * @throws RedisException a failure of a connection or of the router
     */
    public function exchange(array $commands, Deadline $operation, array $readBudgets, Attempt $attempt): array
    {
        $plans = array_map(fn(Command $command): array => $this->plan(command: $command, operation: $operation, attempt: $attempt), $commands);
        $parts = [];
        foreach ($plans as $index => [$sent]) {
            foreach ($sent as [$command, $connection]) {
                $parts[] = [$command, $connection, array_key_exists($index, $readBudgets) ? [0 => $readBudgets[$index]] : []];
            }
        }

        $replies = $this->exchanged(parts: $parts, operation: $operation, attempt: $attempt);
        $results = [];
        $offset = 0;
        foreach ($plans as $index => [$sent, $merge]) {
            $partReplies = array_slice(array: $replies, offset: $offset, length: count($sent));
            $results[] = self::merged(command: $commands[$index], merge: $merge, replies: $partReplies);
            $offset += count($sent);
        }

        return $results;
    }

    /**
     * A failed aggregate with a successful sibling is not a rejected call.
     *
     * @param list<array{Connection, Frame}> $replies
     * @return array{Connection, Frame}
     * @throws ExchangeFailure
     */
    private static function merged(Command $command, Merge $merge, array $replies): array
    {
        $result = $merge->of($replies);
        if ($result[1]->value instanceof ErrorReply && array_any($replies, static fn(array $reply): bool => !$reply[1]->value instanceof ErrorReply)) {
            try {
                $result[0]->valueOf($command, $result[1]);
            } catch (ExchangeFailure $failure) {
                throw PartialClusterExchangeException::afterDispatch($failure);
            }
        }

        return $result;
    }

    /**
     * The primary of the one slot of the commands' keys, or a primary at
     * random when they have none: where a transaction goes (SPEC-001
     * §8.3).
     *
     * @param list<Command> $commands
     *
     * @throws KeysSpanSlotsException when the keys hash to different slots, before anything is sent
     * @throws KeysUnknownException|RedisException
     */
    public function primaryFor(array $commands, Deadline $operation, Attempt $attempt): Connection
    {
        return $this->router->primary(operation: $operation, attempt: $attempt, slot: $this->slotOf($commands));
    }

    /**
     * The one slot of the commands' keys, null when they have none: the
     * keys of a transaction, watched and queued, share one (SPEC-001 §8.3).
     *
     * @param list<Command> $commands
     *
     * @throws KeysSpanSlotsException when the keys hash to different slots
     * @throws KeysUnknownException when a command's keys cannot be found
     */
    public function slotOf(array $commands): ?int
    {
        $family = $this->family();
        $slots = array_values(array_unique(array_merge(...array_map(fn(Command $command): array => $this->slots->slots($command, $family), $commands))));

        return match (count($slots)) {
            0 => null,
            1 => $slots[0],
            default => throw KeysSpanSlotsException::inATransaction($slots),
        };
    }

    /**
     * Where a command goes, and how the replies of its parts make its reply.
     *
     * @return array{list<array{Command, Connection}>, Merge}
     *
     * @throws RedisException
     */
    private function plan(Command $command, Deadline $operation, Attempt $attempt): array
    {
        $family = $this->family();
        $spec = $this->catalog->resolve(argv: $command->words(), family: $family);
        $policy = $spec?->requestPolicy;
        if ($policy === RequestPolicy::Special) {
            return $command->name === 'SCAN' ? $this->scan(command: $command, operation: $operation, attempt: $attempt) : throw CommandNotAllowedException::talksToOneNode($command->name);
        }

        $slots = $this->slots->slots($command, $family);
        if (self::fansOut(policy: $policy, slots: $slots)) {
            $nodes = $this->router->shards(operation: $operation, attempt: $attempt, replicas: $policy === RequestPolicy::AllNodes);

            return [array_map(static fn(Connection $node): array => [$command, $node], $nodes), Merge::byPolicy(policy: $spec?->responsePolicy, command: $command->name)];
        }

        $parts = count($slots) > 1 && $policy === RequestPolicy::MultiShard && $spec !== null ? KeySplit::bySlot($spec, $command) : null;
        if ($parts !== null) {
            return [array_map(fn(array $part): array => [$part[1], $this->router->primary(operation: $operation, attempt: $attempt, slot: $part[0])], $parts), self::mergeOfSplit(response: $spec?->responsePolicy, command: $command, parts: $parts)];
        }

        return [[[$command, $this->router->primary(operation: $operation, attempt: $attempt, slot: self::single(command: $command, slots: $slots))]], Merge::one()];
    }

    /**
     * Whether a command goes to every primary, or every node: one without
     * keys whose policy is `all_shards` or `all_nodes`.
     *
     * @param list<int> $slots the slots of its keys
     */
    private static function fansOut(?RequestPolicy $policy, array $slots): bool
    {
        return $slots === [] && ($policy === RequestPolicy::AllShards || $policy === RequestPolicy::AllNodes);
    }

    /**
     * How the replies of a split command make its reply: in the order of
     * its keys without a response policy (`MGET`), else by the policy.
     *
     * @param list<array{int, Command, non-empty-list<int>}> $parts
     */
    private static function mergeOfSplit(?ResponsePolicy $response, Command $command, array $parts): Merge
    {
        return $response === null ? Merge::inKeyOrder(array_map(static fn(array $part): array => $part[2], $parts)) : Merge::byPolicy(policy: $response, command: $command->name);
    }

    /**
     * The one slot of a command's keys, null for none.
     *
     * @param list<int> $slots
     *
     * @throws KeysSpanSlotsException when there is more than one
     */
    private static function single(Command $command, array $slots): ?int
    {
        return match (count($slots)) {
            0 => null,
            1 => $slots[0],
            default => throw KeysSpanSlotsException::inOneCommand($command->name, $slots),
        };
    }

    /**
     * `SCAN` across the cluster: the cursor names a primary by its first
     * slot and holds that primary's cursor; a primary that is done hands
     * over to the next, and the last ends the scan with "0".
     *
     * @return array{list<array{Command, Connection}>, Merge}
     *
     * @throws ArgumentRefusedException for a cursor this client did not return
     * @throws RedisException
     */
    private function scan(Command $command, Deadline $operation, Attempt $attempt): array
    {
        $words = $command->words();
        $firsts = $this->router->firstSlots(operation: $operation, attempt: $attempt);
        if (($words[1] ?? '') === '0') {
            [$slot, $cursor] = [$firsts[0] ?? 0, '0'];
        } elseif (preg_match(pattern: self::CURSOR, subject: $words[1] ?? '', matches: $match) === 1) {
            [$slot, $cursor] = [(int) $match[1], $match[2]];
        } else {
            throw ArgumentRefusedException::notAClusterCursor();
        }

        $after = array_filter($firsts, static fn(int $first): bool => $first > $slot);
        $next = $after === [] ? null : min($after);
        $node = $this->router->primary(operation: $operation, attempt: $attempt, slot: $slot);

        return [[[Command::of('SCAN', $cursor, ...array_slice(array: $words, offset: 2)), $node]], Merge::scanPage(slot: $slot, next: $next)];
    }

    /**
     * Writes each node's parts, then reads them, then sends again each part
     * a node redirected.
     *
     * @param list<array{Command, Connection, array<int, int|null>}> $parts the command, its node and its read budget
     *
     * @return list<array{Connection, Frame}>
     *
     * @throws RedisException
     */
    private function exchanged(array $parts, Deadline $operation, Attempt $attempt): array
    {
        $groups = [];
        foreach ($parts as $index => [, $connection]) {
            $groups[$connection->node()][] = $index;
        }

        $dispatched = false;
        try {
            foreach ($groups as $indexes) {
                $parts[$indexes[0]][1]->send(commands: array_map(static fn(int $index): Command => $parts[$index][0], $indexes), operation: $operation, attempt: $attempt);
                $dispatched = true;
            }

            $replies = $this->collected(parts: $parts, groups: $groups, operation: $operation);

            return array_map(fn(array $part, array $reply): array => $this->followed(part: $part, reply: $reply, operation: $operation, attempt: $attempt), $parts, $replies);
        } catch (Throwable $failure) {
            $this->router->discardPending();
            if ($dispatched && count($parts) > 1 && $failure instanceof ExchangeFailure && self::locallyUnexecuted($failure)) {
                throw PartialClusterExchangeException::afterDispatch($failure);
            }

            throw $failure;
        }
    }

    /** A failure can be safe to retry at one node without describing the other dispatched parts. */
    private static function locallyUnexecuted(ExchangeFailure $failure): bool
    {
        return $failure->diagnostics->execution === Execution::NotSent || $failure->diagnostics->execution === Execution::Rejected;
    }

    /**
     * @param list<array{Command, Connection, array<int, int|null>}> $parts
     * @param array<string, non-empty-list<int>> $groups
     * @return list<array{Connection, Frame}>
     */
    private function collected(array $parts, array $groups, Deadline $operation): array
    {
        $replies = [];
        foreach ($groups as $indexes) {
            $connection = $parts[$indexes[0]][1];
            $budgets = [];
            foreach ($indexes as $position => $index) {
                $budgets += array_key_exists(0, $parts[$index][2]) ? [$position => $parts[$index][2][0]] : [];
            }

            foreach ($connection->collect(operation: $operation, readBudgets: $budgets) as $position => $frame) {
                $replies[$indexes[$position]] = [$connection, $frame];
            }
        }

        ksort($replies);

        return array_values($replies);
    }

    /**
     * The reply after the redirects: `MOVED` sends the command to the node
     * that has the slot now, `ASK` sends `ASKING` and the command to the
     * node it names, in one write (SPEC-001 §7.3).
     *
     * @param array{Command, Connection, array<int, int|null>} $part the command, its node and its read budget at 0
     * @param array{Connection, Frame} $reply
     *
     * @return array{Connection, Frame}
     *
     * @throws RedirectLimitExceededException|RedisException
     */
    private function followed(array $part, array $reply, Deadline $operation, Attempt $attempt): array
    {
        [$command, , $budgets] = $part;
        [$connection, $frame] = $reply;
        for ($redirects = 1; $frame->value instanceof ErrorReply; ++$redirects) {
            $detour = $this->router->redirected(error: $frame->value, from: $connection, operation: $operation, attempt: $attempt);
            if ($detour === null) {
                break;
            }

            if ($redirects > self::MOST_REDIRECTS) {
                throw RedirectLimitExceededException::afterFive(new Diagnostics(
                    node: $connection->node(),
                    phase: Phase::Read,
                    execution: Execution::Rejected,
                    idempotent: $attempt->idempotent,
                    command: $command->name,
                    attempt: $attempt->number,
                    redirects: $redirects,
                ));
            }

            [$connection, $asking] = $detour;
            $frame = $asking
                ? $connection->exchange(commands: [Command::of('ASKING'), $command], operation: $operation, readBudgets: array_key_exists(0, $budgets) ? [1 => $budgets[0]] : [], attempt: $attempt)[1]
                : $connection->exchange(commands: [$command], operation: $operation, readBudgets: $budgets, attempt: $attempt)[0];
        }

        return [$connection, $frame];
    }

    /** The family of the servers, from the first node that shook hands; Redis before any did. */
    private function family(): ServerFamily
    {
        return $this->router->server()?->family() ?? ServerFamily::Redis;
    }
}
