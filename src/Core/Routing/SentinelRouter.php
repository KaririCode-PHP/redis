<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Enum\ConnectionState;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\NodeRole;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\NoReplicaAvailableException;
use KaririCode\Redis\Exception\OperationDeadlineExceededException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\Exception\RoleMismatchException;
use KaririCode\Redis\Exception\SentinelMasterUnknownException;
use KaririCode\Redis\Exception\SentinelUnreachableException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\ServerInfo;

/**
 * The router of a service Redis Sentinel monitors (SPEC-001 §7.2,
 * ADR-010). To find the primary it asks the Sentinels, in order, for the
 * service's address (`SENTINEL get-master-addr-by-name`), moves the first
 * that names one to the front of its list, and opens that node with a
 * handshake that ends with `ROLE`; a node that does not answer `master` is
 * asked about again after 250 ms, until the operation's deadline, since
 * the Sentinels name the new primary once a failover ends.
 *
 * It looks again whenever its connection is gone: closed by the client,
 * failed, or closed by the server while idle, as a Sentinel closes the
 * clients of a primary it demotes; and after `READONLY`, `LOADING` or
 * `MASTERDOWN` from the primary (§7.4). A primary at a new address gets a
 * connection of its own.
 *
 * For a read that a replica may answer, it asks for the replicas too
 * (`SENTINEL replicas`) and opens the first node of the attempt's
 * preference (ReadOrder); a replica must answer `ROLE` as one that holds a
 * whole copy of the data, since a Sentinel lists a primary it demoted
 * before that node knows. The node answers the reads until it fails or the
 * Sentinels are asked again: when its connection is gone, after a signal
 * of §7.4, and every ten seconds, since a replica that joined or left
 * gives none. While no Sentinel answers, the nodes they named last serve.
 *
 * A Sentinel that does not answer, refused, timed out, reset or breaking
 * the protocol, is skipped. One that answers with an error, such as wrong
 * credentials or an unknown command (not a Sentinel), ends the search with
 * that error, which only a change of the configuration fixes; so does the
 * end of the operation's deadline.
 *
 * Preconditions: the client passes each failure to failed() before the
 * next attempt (Router).
 *
 * Thread-safety: holds a connection per node and the Sentinels' order; one
 * per process and caller, as its client.
 *
 * Side effects: network I/O to the Sentinels, on a connection per question
 * closed after the answer, and to the nodes; a pause of 250 ms while a
 * failover ends.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Configuration\SentinelService;
 * use KaririCode\Redis\Core\Connection\Attempt;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Routing\SentinelRouter;
 * use KaririCode\Redis\ValueObject\Deadline;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $service = new SentinelService(name: 'cache', sentinels: [Endpoint::tcp('10.0.0.1', 26379)]);
 * $handshake = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";
 * $replies = [
 *     $handshake . "*2\r\n\$8\r\n10.0.0.5\r\n\$4\r\n6379\r\n",       // the Sentinel names 10.0.0.5:6379
 *     $handshake . "*3\r\n\$6\r\nmaster\r\n:0\r\n*0\r\n",         // which answers ROLE as a primary
 * ];
 * $router = new SentinelRouter(new ClientConfig($service), static function () use (&$replies): RecordedTransport {
 *     return new RecordedTransport(incoming: [array_shift($replies) ?? '']);
 * });
 *
 * assert($router->primary(Deadline::in(1_000), new Attempt())->node() === '10.0.0.5:6379');
 * assert($router->canFindAnotherPrimary());
 * ```
 *
 * References: ADR-010; ADR-013; SPEC-001 §7.2, §7.4, §9.1 (RD_4705,
 * RD_4730, RD_4731, RD_4732), §15 (S10, S11, S12); redis.io, "Sentinel
 * client spec", `SENTINEL replicas`.
 *
 * @internal
 */
final class SentinelRouter implements Router
{
    /** The pause before asking the Sentinels again when the node they named answered another role (SPEC-001 §7.2). */
    private const int ROLE_PAUSE_MS = 250;

    /** The shortest time between two questions for the replicas. */
    private const int ASK_INTERVAL_NS = 100_000_000;

    /** How old the Sentinels' answer may be for a read from a replica (ADR-013). */
    private const int TRUSTED_NS = 10_000_000_000;

    /** Replies from a node that is not, or not yet, the primary: the Sentinels are asked again (SPEC-001 §7.4). */
    private const array DEMOTED = [ReadOnlyReplicaException::class, ServerLoadingException::class, MasterDownException::class];

    private readonly SentinelService $service;

    /** @var list<Endpoint> the Sentinels in the order to ask them, the last that named a primary first */
    private array $sentinels;

    /** The connection to the primary the Sentinels named last. */
    private ?Connection $primary = null;

    /** @var array<string, Connection> the connection to each replica, by its label */
    private array $replicas = [];

    /** @var array<string, Connection> the node that answers the reads of each preference, by its name */
    private array $readers = [];

    /** @var array{Endpoint, list<Endpoint>, int}|null the primary and the replicas the Sentinels named last, and when */
    private ?array $nodes = null;

    /** When the Sentinels were last asked for the replicas, on the monotonic clock. */
    private int $askedAt = 0;

    /** True when the service's nodes may have changed since the Sentinels named them. */
    private bool $stale = false;

    private readonly ReadOrder $order;

    /**
     * @param ClientConfig $config the client's configuration: its service, and the options each node's connection takes
     * @param Closure(): Transport $transports makes the transport of each socket, a Sentinel's included
     * @param (Closure(int): void)|null $pause waits the milliseconds given; usleep() unless a test counts the pauses
     * @param (Closure(): int)|null $clock the monotonic time in nanoseconds: hrtime(true) unless a test moves it
     *
     * @throws InvalidOptionException when the configuration names no Sentinel
     */
    public function __construct(
        private readonly ClientConfig $config,
        private readonly Closure $transports,
        private readonly ?Closure $pause = null,
        private readonly ?Closure $clock = null,
    ) {
        $this->service = $config->endpoint instanceof SentinelService ? $config->endpoint : throw InvalidOptionException::noSentinel();
        $this->sentinels = $this->service->sentinels;
        $this->order = new ReadOrder(zone: $config->zone, nodeZones: $config->nodeZones, clock: $clock);
    }

    /**
     * The connection to the primary: the one held while it is open, else
     * the node the Sentinels name, opened and checked with `ROLE`.
     *
     * @throws SentinelUnreachableException when no Sentinel answered (RD_4730)
     * @throws SentinelMasterUnknownException when every Sentinel that answered knows no primary of the service (RD_4731)
     * @throws RoleMismatchException when no node the Sentinels named answered as a primary before the deadline (RD_4732)
     * @throws RedisException a Sentinel's error reply, or a failure to open the node they named
     */
    #[\Override]
    public function primary(Deadline $operation, Attempt $attempt): Connection
    {
        $current = $this->primary;
        if ($current !== null) {
            if ($current->tidy() === ConnectionState::Ready) {
                return $current;
            }

            $this->stale = true;
        }

        while (true) {
            $connection = $this->connectionTo($this->address($operation, $attempt));
            try {
                $connection->ready($operation, $attempt);

                return $connection;
            } catch (RoleMismatchException $mismatch) {
                $this->stale = true;
                $this->waitForTheFailover(mismatch: $mismatch, operation: $operation);
            }
        }
    }

    /**
     * The node that answers the reads of the attempt's preference: the one
     * held while it is open and what the Sentinels said is not old, else
     * the first in the preference's order that opens and answers `ROLE` as
     * what the Sentinels say it is. When none does, a preference that
     * leads to the primary finds it as primary() does.
     *
     * @throws NoReplicaAvailableException for Replica and SameZoneOnly, when no node that may answer opens
     * @throws RedisException as primary()
     */
    #[\Override]
    public function reader(Deadline $operation, Attempt $attempt): Connection
    {
        $preference = $attempt->preference;
        if ($preference === ReadPreference::Primary) {
            return $this->primary($operation, $attempt);
        }

        $held = $this->readers[$preference->name] ?? null;
        $this->stale = $this->stale || $held !== null && $held->tidy() !== ConnectionState::Ready;
        $nodes = $this->nodes($operation, $attempt);
        $held = $this->readers[$preference->name] ?? null;
        if ($held !== null && $held->state() === ConnectionState::Ready) {
            return $held;
        }

        $reader = $this->firstReader(nodes: $nodes, operation: $operation, attempt: $attempt);
        if ($reader instanceof Connection) {
            return $this->readers[$preference->name] = $reader;
        }

        $this->stale = true;

        return match ($preference) {
            ReadPreference::Replica, ReadPreference::SameZoneOnly => ReadOrder::noneOpened(last: $reader, asked: $this->service->label(), attempt: $attempt),
            default => $this->primary($operation, $attempt),
        };
    }

    /**
     * Makes the next attempt ask the Sentinels again after a signal of
     * §7.4: a failed connection, or `READONLY`, `LOADING` or `MASTERDOWN`,
     * which also closes the primary's connection when it comes from it. The
     * node that failed is asked after the others for a while; RD_4705 names
     * the service.
     */
    #[\Override]
    public function failed(ExchangeFailure $failure): void
    {
        $execution = $failure->diagnostics->execution;
        $isDemoted = in_array(needle: $failure::class, haystack: self::DEMOTED, strict: true);
        if (!$isDemoted && ($execution === Execution::Rejected || $execution === Execution::Executed)) {
            return;
        }

        if ($isDemoted && $this->primary !== null && $this->primary->node() === $failure->diagnostics->node) {
            $this->primary->close();
        }

        $this->stale = true;
        $this->readers = [];
        if (!$failure instanceof NoReplicaAvailableException) {
            $this->order->avoid($failure->diagnostics->node);
        }
    }

    /** Always: after a failover the Sentinels name another node (ADR-010). */
    #[\Override]
    public function canFindAnotherPrimary(): bool
    {
        return true;
    }

    /** What the primary said about itself, or a replica when the client has only read. */
    #[\Override]
    public function server(): ?ServerInfo
    {
        foreach ([$this->primary, ...array_values($this->replicas)] as $connection) {
            $server = $connection?->server();
            if ($server !== null) {
                return $server;
            }
        }

        return null;
    }

    #[\Override]
    public function close(): void
    {
        $this->primary?->close();
        foreach ($this->replicas as $connection) {
            $connection->close();
        }
    }

    /**
     * The first node that opens, in the order of the attempt's preference,
     * and answers `ROLE` as what the Sentinels say it is, or how the last
     * one failed; null when the preference leaves none to ask.
     *
     * @param array{Endpoint, list<Endpoint>, int} $nodes as nodes() gives them
     *
     * @throws RedisException a failure that another node would not mend
     */
    private function firstReader(array $nodes, Deadline $operation, Attempt $attempt): Connection|ExchangeFailure|null
    {
        [$primary, $replicas] = $nodes;

        return $this->order->firstThatOpens(
            $this->order->nodes(preference: $attempt->preference, primary: $primary, replicas: $replicas),
            function (Endpoint $node, bool $isReplica) use ($operation, $attempt): Connection {
                $connection = $isReplica ? $this->replicaAt($node) : $this->connectionTo($node);
                $connection->ready($operation, $attempt);

                return $connection;
            },
        );
    }

    /**
     * The primary and the replicas to read from: those the Sentinels named
     * less than ten seconds ago, unless something happened since that may
     * have changed them, else those they name now, asked at most once per
     * 100 ms. While none of them answers, those they named last stay for
     * another ten seconds.
     *
     * @return array{Endpoint, list<Endpoint>, int}
     *
     * @throws RedisException as search(), when they never named one, or answer an error
     */
    private function nodes(Deadline $operation, Attempt $attempt): array
    {
        $nodes = $this->nodes;
        $age = $this->now() - $this->askedAt;
        if ($nodes !== null && ($age < self::ASK_INTERVAL_NS || !$this->stale && $age < self::TRUSTED_NS)) {
            return $nodes;
        }

        try {
            [$primary, $replicas] = $this->search(questions: [$this->question('get-master-addr-by-name'), $this->question('replicas')], operation: $operation, attempt: $attempt);
            $nodes = [$primary, $replicas, $this->now()];
            $this->leaveAllBut($primary, $replicas);
        } catch (SentinelUnreachableException|SentinelMasterUnknownException|OperationDeadlineExceededException $silence) {
            $nodes ??= throw $silence;
        }

        $this->askedAt = $this->now();
        $this->stale = false;

        return $this->nodes = $nodes;
    }

    /**
     * Closes the connections to nodes the Sentinels no longer name: a
     * replica that left, or the primary of before a failover, which takes
     * writes until a Sentinel tells it and then loses them.
     *
     * @param list<Endpoint> $replicas
     */
    private function leaveAllBut(Endpoint $primary, array $replicas): void
    {
        $this->readers = [];
        if ($this->primary !== null && $this->primary->node() !== $primary->label()) {
            $this->primary->close();
            $this->primary = null;
        }

        $named = array_map(static fn(Endpoint $replica): string => $replica->label(), $replicas);
        foreach (array_diff_key($this->replicas, array_flip($named)) as $label => $connection) {
            $connection->close();
            unset($this->replicas[$label]);
        }
    }

    /**
     * The address of the primary: the one that came with the replicas less
     * than 100 ms ago, when nothing happened since that may have changed
     * it, else the one the Sentinels name now, which reads fall back to
     * from then on.
     *
     * @throws RedisException as search()
     */
    private function address(Deadline $operation, Attempt $attempt): Endpoint
    {
        if ($this->nodes !== null && !$this->stale && $this->now() - $this->nodes[2] < self::ASK_INTERVAL_NS) {
            return $this->nodes[0];
        }

        $address = $this->search(questions: [$this->question('get-master-addr-by-name')], operation: $operation, attempt: $attempt)[0];
        if ($this->nodes !== null) {
            $this->nodes[0] = $address;
        }

        return $address;
    }

    /**
     * Steps 1 and 2 of SPEC-001 §7.2: the address of the primary, and of
     * the replicas when asked, from the first Sentinel that knows the
     * service, which then moves to the front. The last Sentinel's silence
     * is RD_4730 when none said `null` before it; any `null` makes the end
     * RD_4731.
     *
     * @param non-empty-list<Command> $questions as ask() takes them
     *
     * @return array{Endpoint, list<Endpoint>}
     *
     * @throws SentinelUnreachableException|SentinelMasterUnknownException|RedisException
     */
    private function search(array $questions, Deadline $operation, Attempt $attempt): array
    {
        $unknown = false;
        $last = array_key_last($this->sentinels);
        foreach ($this->sentinels as $position => $sentinel) {
            try {
                $nodes = $this->ask(sentinel: $sentinel, questions: $questions, operation: $operation, attempt: $attempt);
            } catch (ExchangeFailure $failure) {
                $this->skip(failure: $failure, ends: $position === $last && !$unknown, attempt: $attempt);

                continue;
            }

            if ($nodes === null) {
                $unknown = true;

                continue;
            }

            $others = $this->sentinels;
            unset($others[$position]);
            $this->sentinels = [$sentinel, ...$others];

            return $nodes;
        }

        throw SentinelMasterUnknownException::byEverySentinel();
    }

    /**
     * Goes past a Sentinel that did not answer, or ends the search: with
     * its failure when it answered an error, a reply of another shape or
     * the deadline's end, and with RD_4730 when it $ends the list and no
     * Sentinel before it said `null`.
     *
     * @throws SentinelUnreachableException|RedisException
     */
    private function skip(ExchangeFailure $failure, bool $ends, Attempt $attempt): void
    {
        if (!Unanswered::is($failure)) {
            throw $failure;
        }

        if ($ends) {
            throw SentinelUnreachableException::noneAnswered($this->unreachable(silence: $failure, attempt: $attempt));
        }
    }

    /** A question to a Sentinel about the service. */
    private function question(string $what): Command
    {
        return Command::of('SENTINEL', $what, $this->service->name);
    }

    /**
     * Asks $sentinel for the address of the service's primary, and of its
     * replicas when that is a second question, in one round trip on a
     * connection of its own that closes after the answer: null when the
     * Sentinel knows no primary of the service.
     *
     * @param non-empty-list<Command> $questions
     *
     * @return array{Endpoint, list<Endpoint>}|null
     *
     * @throws RedisException
     */
    private function ask(Endpoint $sentinel, array $questions, Deadline $operation, Attempt $attempt): ?array
    {
        $connection = new Connection($this->config->atSentinel(sentinel: $sentinel, credentials: $this->service->credentials), $this->transports);
        $shape = new ReplyShape($connection->node());
        try {
            $replies = $connection->exchange(commands: $questions, operation: $operation, attempt: $attempt);
            $primary = $shape->primaryAddress($questions[0], $connection->valueOf($questions[0], $replies[0]));
            if ($primary === null) {
                return null;
            }

            return [$primary, isset($questions[1]) ? $shape->replicaAddresses($questions[1], $connection->valueOf($questions[1], $replies[1])) : []];
        } finally {
            $connection->close();
        }
    }

    /**
     * The connection to the primary at $address: the one held when the
     * Sentinels name the same node, else a new one that checks `ROLE`
     * answers `master`.
     */
    private function connectionTo(Endpoint $address): Connection
    {
        if ($this->primary === null || $this->primary->node() !== $address->label()) {
            $this->primary = Connection::inRole(role: NodeRole::Primary, config: $this->config->atNode($address), transports: $this->transports);
        }

        return $this->primary;
    }

    /** The connection to the replica at $address, which takes only reads and checks `ROLE`, made the first time it is needed. */
    private function replicaAt(Endpoint $address): Connection
    {
        return $this->replicas[$address->label()] ??= Connection::inRole(role: NodeRole::Replica, config: $this->config->atNode($address), transports: $this->transports);
    }

    /** The monotonic time, in nanoseconds. */
    private function now(): int
    {
        return $this->clock === null ? hrtime(true) : ($this->clock)();
    }

    /**
     * Step 3 of SPEC-001 §7.2: waits 250 ms for the failover to end, or
     * throws $mismatch when the operation's deadline comes first.
     *
     * @throws RoleMismatchException
     */
    private function waitForTheFailover(RoleMismatchException $mismatch, Deadline $operation): void
    {
        $remaining = $operation->remainingMilliseconds(hrtime(true));
        if ($remaining !== null && $remaining <= self::ROLE_PAUSE_MS) {
            throw $mismatch;
        }

        if ($this->pause === null) {
            usleep(self::ROLE_PAUSE_MS * 1_000);
        } else {
            ($this->pause)(self::ROLE_PAUSE_MS);
        }
    }

    /**
     * The diagnostics of RD_4730: the service, the attempt, and how the
     * last Sentinel failed; the caller's command was not sent.
     */
    private function unreachable(ExchangeFailure $silence, Attempt $attempt): Diagnostics
    {
        $last = $silence->diagnostics;

        return new Diagnostics(
            node: $this->service->label(),
            phase: $last->phase,
            execution: Execution::NotSent,
            idempotent: $attempt->idempotent,
            elapsedMs: $last->elapsedMs,
            limitMs: $last->limitMs,
            command: $last->command,
            attempt: $attempt->number,
            systemError: $last->systemError,
        );
    }
}
