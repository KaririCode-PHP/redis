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
use KaririCode\Redis\Exception\RedisCode;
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
 * at random. For an attempt whose preference allows replicas, a node the
 * preference names stands for each primary, except in a `SCAN` (ADR-013).
 * Every node's commands are written before any reply is read, and a
 * `MOVED` or `ASK` sends again only the command that got it, up to five
 * times (§7.3). A transaction and its `WATCH` go whole to one primary, and
 * whole to the node a redirect names (§8.3).
 *
 * Preconditions: the commands are checked and carry the key prefix; an
 * attempt has another preference than the primary only when a replica may
 * answer them all (ReplicaReads).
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
 * References: ADR-011; ADR-013; SPEC-001 §7.3, §8.2, §8.3, §8.4; redis.io
 * "Redis cluster specification", "Redis command tips".
 *
 * @internal
 */
final readonly class ClusterDispatcher
{
    /** The redirects one command follows before RD_4700 (SPEC-001 §7.3). */
    private const int MOST_REDIRECTS = 5;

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
     * Sends commands that a node runs or refuses as one, a transaction or
     * its `WATCH`, to the primary of the one slot of their keys, or to a
     * primary at random when they have none (SPEC-001 §8.3). A `MOVED` or
     * `ASK` to any of them means that the node ran none, so all of them go
     * to the node it names, after `ASKING` for an `ASK`.
     *
     * @param non-empty-list<Command> $commands
     *
     * @return array{Connection, list<Frame>, bool} the node that took them, its reply to each, and whether it took
     *                                              them only after `ASKING`
     *
     * @throws KeysSpanSlotsException|KeysUnknownException before anything is sent
     * @throws RedirectLimitExceededException at the sixth redirect
     * @throws RedisException a failure of a connection or of the router
     */
    public function together(array $commands, Deadline $operation, Attempt $attempt): array
    {
        $primary = $this->router->primary(operation: $operation, attempt: $attempt, slot: $this->slotOf($commands));
        $frames = $primary->exchange(commands: $commands, operation: $operation, attempt: $attempt);

        return $this->followed(unit: [$commands, []], answer: [$primary, $frames], operation: $operation, attempt: $attempt);
    }

    /**
     * Whether $from redirected one of the commands these frames answer; the
     * map then has the slot's new owner, when the redirect was `MOVED`.
     *
     * @param list<Frame> $frames
     *
     * @throws RedisException when the map must be read again and cannot be
     */
    public function isRedirected(array $frames, Connection $from, Deadline $operation): bool
    {
        $redirect = self::redirect($frames);

        return $redirect !== null && $this->router->redirected(error: $redirect[1], from: $from, operation: $operation, attempt: new Attempt()) !== null;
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
            $nodes = $policy === RequestPolicy::AllNodes ? $this->router->nodes($operation, $attempt) : $this->router->shards($operation, $attempt);

            return [array_map(static fn(Connection $node): array => [$command, $node], $nodes), Merge::byPolicy(policy: $spec?->responsePolicy, command: $command->name)];
        }

        $parts = count($slots) > 1 && $policy === RequestPolicy::MultiShard && $spec !== null ? KeySplit::bySlot($spec, $command) : null;
        if ($parts !== null) {
            return [array_map(fn(array $part): array => [$part[1], $this->router->reader(operation: $operation, attempt: $attempt, slot: $part[0])], $parts), self::mergeOfSplit(response: $spec?->responsePolicy, command: $command, parts: $parts)];
        }

        return [[[$command, $this->router->reader(operation: $operation, attempt: $attempt, slot: self::single(command: $command, slots: $slots))]], Merge::one()];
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
     * slot and holds the cursor its node gave; a primary that is done hands
     * over to the next, and the last ends the scan with "0". A primary
     * other than the node that gave the cursor starts again (ClusterScan).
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
        $cursor = $words[1] ?? '';
        $place = $cursor === '0' ? ClusterScan::from($firsts[0] ?? 0) : ClusterScan::parse($cursor) ?? throw ArgumentRefusedException::notAClusterCursor();
        $after = array_filter($firsts, static fn(int $first): bool => $first > $place->slot);
        $next = $after === [] ? null : min($after);
        $primary = $this->router->primary(operation: $operation, attempt: $attempt, slot: $place->slot);

        return [[[Command::of('SCAN', $place->cursorFor($primary->node()), ...array_slice(array: $words, offset: 2)), $primary]], Merge::scanPage(slot: $place->slot, next: $next)];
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
            $groups[spl_object_id($connection)][] = $index;
        }

        $dispatched = false;
        try {
            foreach ($groups as $indexes) {
                $parts[$indexes[0]][1]->send(commands: array_map(static fn(int $index): Command => $parts[$index][0], $indexes), operation: $operation, attempt: $attempt);
                $dispatched = true;
            }

            $replies = $this->collected(parts: $parts, groups: $groups, operation: $operation);

            return array_map(function (array $part, array $reply) use ($operation, $attempt): array {
                [$connection, $frames] = $this->followed(unit: [[$part[0]], $part[2]], answer: [$reply[0], [$reply[1]]], operation: $operation, attempt: $attempt);

                return [$connection, $frames[0]];
            }, $parts, $replies);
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
     * @param array<int, non-empty-list<int>> $groups the positions of the parts each connection was sent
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
     * The replies after the redirects: `MOVED` sends the commands to the
     * node that has the slot now, `ASK` sends `ASKING` and the commands to
     * the node it names, in one write (SPEC-001 §7.3).
     *
     * @param array{non-empty-list<Command>, array<int, int|null>} $unit the commands a node runs or refuses as one,
     *                                                                   and their read budgets by position
     * @param array{Connection, list<Frame>} $answer the first node asked, and its replies
     *
     * @return array{Connection, list<Frame>, bool} the last node asked, its replies, and whether they came after
     *                                              `ASKING`
     *
     * @throws RedirectLimitExceededException|RedisException
     */
    private function followed(array $unit, array $answer, Deadline $operation, Attempt $attempt): array
    {
        [$connection, $frames] = $answer;
        $isAsking = false;
        for ($redirects = 1; ($redirect = self::redirect($frames)) !== null; ++$redirects) {
            $detour = $this->router->redirected(error: $redirect[1], from: $connection, operation: $operation, attempt: $attempt);
            if ($detour === null) {
                break;
            }

            if ($redirects > self::MOST_REDIRECTS) {
                throw RedirectLimitExceededException::afterFive(new Diagnostics(
                    node: $connection->node(),
                    phase: Phase::Read,
                    execution: Execution::Rejected,
                    idempotent: $attempt->idempotent,
                    command: $unit[0][$redirect[0]]->name,
                    attempt: $attempt->number,
                    redirects: $redirects,
                ));
            }

            [$connection, $isAsking] = $detour;
            $frames = $this->resent(unit: $unit, detour: $detour, operation: $operation, attempt: $attempt);
        }

        return [$connection, $frames, $isAsking];
    }

    /**
     * The replies of the node a redirect names, after `ASKING` when the
     * redirect was `ASK`.
     *
     * @param array{non-empty-list<Command>, array<int, int|null>} $unit
     * @param array{Connection, bool} $detour
     *
     * @return list<Frame>
     *
     * @throws RedisException
     */
    private function resent(array $unit, array $detour, Deadline $operation, Attempt $attempt): array
    {
        [$commands, $budgets] = $unit;
        [$connection, $isAsking] = $detour;
        if (!$isAsking) {
            return $connection->exchange(commands: $commands, operation: $operation, readBudgets: $budgets, attempt: $attempt);
        }

        $shifted = [];
        foreach ($budgets as $position => $budget) {
            $shifted[$position + 1] = $budget;
        }

        return array_slice(array: $connection->exchange(commands: [Command::of('ASKING'), ...$commands], operation: $operation, readBudgets: $shifted, attempt: $attempt), offset: 1);
    }

    /**
     * The `MOVED` or `ASK` that refused the commands, with its position:
     * the first error among the replies, since one before it, such as a
     * refused `MULTI`, means that the commands were not taken as one.
     *
     * @param list<Frame> $frames
     *
     * @return array{int, ErrorReply}|null
     */
    private static function redirect(array $frames): ?array
    {
        foreach ($frames as $position => $frame) {
            if ($frame->value instanceof ErrorReply) {
                return $frame->value->code() === RedisCode::ClusterRedirectUnexpected ? [$position, $frame->value] : null;
            }
        }

        return null;
    }

    /** The family of the servers, from the first node that shook hands; Redis before any did. */
    private function family(): ServerFamily
    {
        return $this->router->server()?->family() ?? ServerFamily::Redis;
    }
}
