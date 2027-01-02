<?php

declare(strict_types=1);

namespace KaririCode\Redis;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Configuration\SentinelService;
use KaririCode\Redis\Contract\HashCommands;
use KaririCode\Redis\Contract\KeyCommands;
use KaririCode\Redis\Contract\ListCommands;
use KaririCode\Redis\Contract\ServerCommands;
use KaririCode\Redis\Contract\SetCommands;
use KaririCode\Redis\Contract\SortedSetCommands;
use KaririCode\Redis\Contract\StringCommands;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Catalog\BlockTime;
use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\ReplicaReads;
use KaririCode\Redis\Core\Command\HashMethods;
use KaririCode\Redis\Core\Command\KeyMethods;
use KaririCode\Redis\Core\Command\ListMethods;
use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Core\Command\ServerMethods;
use KaririCode\Redis\Core\Command\SetMethods;
use KaririCode\Redis\Core\Command\SortedSetMethods;
use KaririCode\Redis\Core\Command\StringMethods;
use KaririCode\Redis\Core\Connection\Attempt;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\StreamTransport;
use KaririCode\Redis\Core\Execution\KeyPrefix;
use KaririCode\Redis\Core\Execution\Script;
use KaririCode\Redis\Core\Execution\WatchScope;
use KaririCode\Redis\Core\Routing\ClusterDispatcher;
use KaririCode\Redis\Core\Routing\ClusterRouter;
use KaririCode\Redis\Core\Routing\Router;
use KaririCode\Redis\Core\Routing\SentinelRouter;
use KaririCode\Redis\Core\Routing\SlotFinder;
use KaririCode\Redis\Core\Routing\StandaloneRouter;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\FrameKind;
use KaririCode\Redis\Enum\Idempotent;
use KaririCode\Redis\Enum\ReadPreference;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\ConflictingOptionsException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\KeysUnknownException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\KeysSpanSlotsException;
use KaririCode\Redis\Exception\RedisCode;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\Exception\ScriptNotFoundException;
use KaririCode\Redis\Exception\TransactionDiscardedException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\PipelineResult;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\ServerInfo;
use KaririCode\Redis\ValueObject\TransactionResult;

/**
 * Reads and changes an application's data in one Redis or Valkey server, in
 * a service Redis Sentinel monitors or in a cluster (SPEC-001 §7, §8.1). It
 * runs any command with `execute()`, over connections that the calls open,
 * and returns the reply in the model of ADR-004, a missing value as null
 * and an error as the exception of its code. Under Sentinel, the first call
 * asks the Sentinels for the nodes, and a call after a failover finds the
 * new primary. The typed commands of ADR-026 (`StringCommands`,
 * `KeyCommands`, `HashCommands`, `ListCommands`, `SetCommands`,
 * `SortedSetCommands`, `ServerCommands`) check their arguments before
 * sending and read one documented shape, the same in RESP2 and RESP3.
 *
 * Every call has one deadline (ADR-009), the configured operation budget or
 * the one the caller passes, and it bounds the connect, the handshake and
 * the reply together. A blocking command adds its block time to its reply's
 * read budget and to the default deadline, so `BLPOP jobs 30` waits thirty
 * seconds while a dead node still fails any other command within the read
 * budget; a block time of 0 waits without end and needs `Deadline::none()`.
 *
 * A failed call runs again as the configured `RetryPolicy` decides
 * (ADR-012), after the delay it asks for and only within the deadline. The
 * client itself never repeats a call whose command may have run (the reply
 * was lost) unless the command only reads or the call is marked
 * `Idempotent::Yes`. A client of one node surfaces `READONLY`, having no
 * other primary to find; a client of a Sentinel service asks the Sentinels
 * again (ADR-010). The failure that ends a call is the last one, its
 * diagnostics counting the attempts.
 *
 * In a cluster and under Sentinel, the configuration's `ReadPreference`
 * lets replicas answer the commands that only read (ADR-013); a replica's
 * value can be older than the last write. `withReadPreference()` returns a
 * view of the client that reads by another preference, for some calls.
 * Every other command goes to the primary, and with it a batch it belongs
 * to, so a batch reads its own writes; and so do the reads of a
 * `transaction()` that watches keys, while it is built.
 *
 * With a key prefix (ADR-015), every key a command names takes it and
 * every key a reply names loses it; `SCAN` lists only the prefix's keys,
 * and a command the catalog does not know needs its keys marked with `Key`.
 *
 * `pipeline()` sends a batch in one round trip and returns a
 * `PipelineResult`, a refused command as an error at its position;
 * `transaction()` wraps the commands its callable returns in `MULTI` and
 * `EXEC`, after `WATCH` when asked, and returns a `TransactionResult`;
 * `runScript()` runs a `Script` by its digest and sends its source when the
 * server lacks it (SPEC-001 §8.2, §8.3, §8.6).
 *
 * Preconditions: `execute()` and the batches refuse, before sending them,
 * Pub/Sub (it holds a connection of its own, ADR-018), the commands that
 * change what the client keeps for its connection (`SELECT`, `AUTH`,
 * `HELLO`, `RESET`, `QUIT`: set them in `ClientConfig`), those that change
 * what a cluster node takes (`READONLY`, `READWRITE`, `ASKING`: the client
 * sends them), those that change how many replies the server sends
 * (`MONITOR`, `SYNC`, `PSYNC`, `CLIENT REPLY`), and those `transaction()`
 * sends itself (`MULTI`, `EXEC`, `DISCARD`, `WATCH`, `UNWATCH`); under a
 * prefix, those that reach beyond it (`FLUSHDB`, `FLUSHALL`, `DBSIZE`,
 * `KEYS`, `RANDOMKEY`). A batch also refuses a blocking command, which
 * `blockingPipeline()` takes.
 *
 * Thread-safety: one per process and caller; after `fork()` the child's
 * first call opens a connection of its own (ADR-008).
 *
 * Side effects: network I/O, and a wait before each retry. With persistent
 * sockets it registers a shutdown function, which PHP keeps until the process
 * ends.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Client;
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\RecordedTransport;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * // Recorded protocol replies; no server or application data is touched.
 * $transport = new RecordedTransport(incoming: ["%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n", "$3\r\nana\r\n"]);
 * $client = new Client(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
 * assert($client->get('cart:42') === 'ana');
 * $expected = new Encoder()->encode(Command::of('GET', 'cart:42'));
 * assert(str_ends_with($transport->written, $expected));
 * $client->close();
 * ```
 *
 * References: ADR-004; ADR-007; ADR-008; ADR-009; ADR-010; ADR-012;
 * ADR-013; ADR-014; ADR-015; ADR-018; ADR-026; SPEC-001 §6.3, §7.1, §7.2,
 * §7.3, §8.1, §8.2, §8.3, §8.5, §8.6, §13.6.
 *
 * @api
 */
final class Client implements StringCommands, KeyCommands, HashCommands, ListCommands, SetCommands, SortedSetCommands, ServerCommands
{
    use StringMethods;
    use KeyMethods;
    use HashMethods;
    use ListMethods;
    use SetMethods;
    use SortedSetMethods;
    use ServerMethods;

    /** Pub/Sub, which the subscriber of ADR-018 runs on a connection of its own. */
    private const array PUB_SUB = ['SUBSCRIBE', 'PSUBSCRIBE', 'SSUBSCRIBE', 'UNSUBSCRIBE', 'PUNSUBSCRIBE', 'SUNSUBSCRIBE'];

    /** Commands that change what the client keeps for its connection, which the handshake sets. */
    private const array CONNECTION_STATE = ['SELECT', 'AUTH', 'HELLO', 'RESET', 'QUIT'];

    /** Commands that change which commands a cluster node takes, which the client sends with a replica's handshake or a redirect. */
    private const array NODE_CHOICE = ['READONLY', 'READWRITE', 'ASKING'];

    /** Commands after which the server no longer sends one reply per command. */
    private const array REPLY_COUNT = ['MONITOR', 'SYNC', 'PSYNC'];

    /** Commands that transaction() sends itself, around the commands it queues. */
    private const array TRANSACTION = ['MULTI', 'EXEC', 'DISCARD', 'WATCH', 'UNWATCH'];

    /** Refusals for the state of the node, not for the command: nothing ran, and another node or moment takes it (SPEC-001 §8.5). */
    private const array NODE_REFUSALS = [
        RedisCode::ClusterRedirectUnexpected,
        RedisCode::ReadOnlyReplica,
        RedisCode::ServerLoading,
        RedisCode::MasterDown,
        RedisCode::ClusterDown,
        RedisCode::TryAgain,
    ];

    private readonly Router $router;

    private readonly BlockTime $blockTimes;

    private readonly CommandCatalog $catalog;

    private readonly ReplicaReads $replicaReads;

    /** Open while a transaction that watches keys is built, when no replica is read. */
    private readonly WatchScope $watches;

    private readonly ?KeyPrefix $prefix;

    private readonly ReplyShape $shape;

    /** The sender of a cluster's commands; null outside a cluster. */
    private readonly ?ClusterDispatcher $cluster;

    /**
     * @param (Closure(): Transport)|null $transports makes the transport of each connection; a StreamTransport by default
     */
    public function __construct(
        private ClientConfig $config,
        ?Closure $transports = null,
    ) {
        $transports ??= static fn(): Transport => new StreamTransport();
        $endpoint = $config->endpoint;
        $cluster = $endpoint instanceof ClusterSeeds ? new ClusterRouter($config, $transports) : null;
        $this->router = match (true) {
            $cluster !== null => $cluster,
            $endpoint instanceof SentinelService => new SentinelRouter($config, $transports),
            default => new StandaloneRouter($config, $transports),
        };
        $this->blockTimes = new BlockTime();
        $this->catalog = new CommandCatalog();
        $this->replicaReads = new ReplicaReads($this->catalog);
        $this->watches = new WatchScope();
        $this->cluster = $cluster === null ? null : new ClusterDispatcher(router: $cluster, catalog: $this->catalog, slots: new SlotFinder($this->catalog));
        $this->prefix = $config->prefix === '' ? null : new KeyPrefix($config->prefix);
        $this->shape = new ReplyShape($config->endpoint->label());
    }

    /**
     * A client for a DSN of SPEC-001 §10.2.
     *
     * @throws RedisException a configuration failure (RD_4600 to RD_4606) when the DSN is refused
     */
    public static function fromDsn(#[\SensitiveParameter] string $dsn): self
    {
        return new self(ClientConfig::fromDsn($dsn));
    }

    /**
     * This client with another read preference, for the calls that need one:
     * `$client->withReadPreference(ReadPreference::PreferReplica)->get($key)`.
     * The two share the connections and what the client knows of the
     * topology, so the view costs no connection of its own and `close()` on
     * either closes both; this client keeps its preference.
     *
     * @throws ConflictingOptionsException when the preference needs a zone, or replicas, that the configuration lacks
     */
    public function withReadPreference(ReadPreference $preference): self
    {
        $config = $this->config->withReadPreference($preference);
        $view = clone $this;
        $view->config = $config;

        return $view;
    }

    /**
     * Runs one command and returns the value of its reply (ADR-004), again
     * after a failure the retry policy allows (ADR-012).
     *
     * @param Deadline|null $deadline the deadline of the whole call, retries included; the configured operation
     *                                budget, plus a block time, by default
     * @param Idempotent $idempotent Yes when the call may run twice although its command writes, so a lost reply
     *                               does not end it
     *
     * @throws CommandNotAllowedException when execute() does not run the command, or the key prefix forbids it
     * @throws KeysUnknownException when a key prefix is set and the command's keys cannot be found
     * @throws ArgumentRefusedException when a block time of 0 comes without Deadline::none()
     * @throws RedisException a failure of the connection, or the exception of the server's error reply: the last
     *                        attempt's
     *
     * @phpstan-impure
     */
    public function execute(Command $command, ?Deadline $deadline = null, Idempotent $idempotent = Idempotent::No): mixed
    {
        $this->admit($command);
        $block = $this->blockTimes->of($command);
        if ($block === 0 && $deadline?->isNone() !== true) {
            throw ArgumentRefusedException::blocksWithoutDeadline($command->name);
        }

        $sent = $this->prefix?->apply(command: $command, family: $this->family()) ?? $command;
        $operation = $deadline ?? Deadline::in(min($this->config->timeouts->operationMs + ($block ?? 0), Deadline::LONGEST_MS));
        $readBudgets = $this->readBudgets($block);
        $attempt = new Attempt(idempotent: $idempotent === Idempotent::Yes || $this->readsOnly($sent), preference: $this->preferenceFor([$sent]));

        return $this->retrying(
            exchange: function (Attempt $attempt) use ($sent, $operation, $readBudgets): mixed {
                [$connection, $reply] = $this->sent(commands: [$sent], operation: $operation, readBudgets: $readBudgets, attempt: $attempt)[0];

                return $this->valueOf(connection: $connection, command: $sent, reply: $reply);
            },
            operation: $operation,
            attempt: $attempt,
        );
    }

    /**
     * Sends the commands in one round trip and returns their replies in
     * the order sent (SPEC-001 §8.2): every command is written before any
     * reply is read, and a refused command is a `Reply\ErrorReply` at its
     * position while the others run (ADR-007). The batch has one deadline,
     * the operation budget, and runs again as `execute()` would, when the
     * server ran none of it or every command only reads (§8.5). A batch
     * that only reads goes where the read preference says, and to the next
     * node when one is not ready to serve; any other goes to the primary.
     *
     * @throws CommandNotAllowedException for a command execute() refuses, one of transaction()'s, or a blocking one
     * @throws KeysUnknownException when a key prefix is set and the keys of a command cannot be found
     * @throws RedisException a failure of the connection
     *
     * @phpstan-impure
     */
    public function pipeline(Command ...$commands): PipelineResult
    {
        return $this->batch(commands: array_values($commands), deadline: null, blocking: false);
    }

    /**
     * As `pipeline()`, with blocking commands allowed for this batch
     * (ADR-009): each adds its block time to its reply's read budget and,
     * when $deadline is null, to the batch's default deadline; a block time
     * of 0 needs `Deadline::none()`. Every reply after a blocking command
     * waits for it.
     *
     * @throws ArgumentRefusedException when a block time of 0 comes without Deadline::none()
     * @throws CommandNotAllowedException for a command execute() refuses, or one of transaction()'s
     * @throws KeysUnknownException when a key prefix is set and the keys of a command cannot be found
     * @throws RedisException a failure of the connection
     *
     * @phpstan-impure
     */
    public function blockingPipeline(?Deadline $deadline, Command ...$commands): PipelineResult
    {
        return $this->batch(commands: array_values($commands), deadline: $deadline, blocking: true);
    }

    /**
     * Runs the commands $build returns as one transaction (SPEC-001 §8.3):
     * `WATCH` on the $watch keys first, when there are any; then $build,
     * whose reads through this client see the watched values; then `MULTI`,
     * the commands and `EXEC` in one round trip. A watched key that changed,
     * or a connection that closed in between and took the `WATCH` with it,
     * makes the result aborted, with nothing run: build it again. When
     * $build throws, the keys are unwatched before its exception goes on.
     * Without `WATCH`, the round trip runs again only when it was not sent,
     * or when the node refused it for its own state (`READONLY` after a
     * failover, `LOADING`, `CLUSTERDOWN`, `TRYAGAIN`), as `execute()` would;
     * with it, never, since a new connection would not hold the `WATCH`.
     *
     * In a cluster it goes to the primary of the one slot of its keys, and
     * whole to the node a `MOVED` or `ASK` names; a slot that moved after
     * the `WATCH` makes the result aborted.
     *
     * @param callable(): iterable<Command> $build the commands to queue, in order
     * @param list<string> $watch the keys whose change aborts the transaction
     *
     * @throws TransactionDiscardedException when the server refused a queued command (EXECABORT), naming it
     * @throws CommandNotAllowedException for a command execute() refuses, one of transaction()'s, or a blocking one
     * @throws KeysUnknownException when a key prefix is set and the keys of a command cannot be found
     * @throws RedisException a failure of the connection
     *
     * @phpstan-impure
     */
    public function transaction(callable $build, array $watch = []): TransactionResult
    {
        $watching = $watch === [] ? [] : [$this->prefix?->apply(command: Command::of('WATCH', ...$watch), family: $this->family()) ?? Command::of('WATCH', ...$watch)];
        $session = $watching === [] ? null : $this->watched($watching[0]);
        $built = false;
        try {
            $queued = $watching === [] ? $this->queued($build()) : $this->watches->during(fn(): array => $this->queued($build()));
            $this->cluster?->slotOf([...$watching, ...$queued]);
            $built = true;
        } finally {
            if (!$built && $session !== null) {
                $this->unwatched($session);
            }
        }

        if ($watch !== [] && $session === null) {
            return TransactionResult::aborted();
        }

        return $this->committed(queued: $queued, watching: $session);
    }

    /**
     * Runs the script with `EVALSHA` (`EVALSHA_RO` when it only reads) and,
     * when the server does not have it (`NOSCRIPT`), with `EVAL` (`EVAL_RO`)
     * and its source, the same keys and arguments (SPEC-001 §8.6). The keys
     * take the key prefix (ADR-015).
     *
     * @param list<string> $keys
     * @param list<string|int|float> $arguments
     *
     * @throws RedisException a failure of the connection, or the exception of the script's error
     *
     * @phpstan-impure
     */
    public function runScript(Script $script, array $keys = [], array $arguments = []): mixed
    {
        $words = [count($keys), ...$keys, ...$arguments];
        try {
            return $this->execute(Command::of($script->readsOnly ? 'EVALSHA_RO' : 'EVALSHA', $script->sha1, ...$words));
        } catch (ScriptNotFoundException) {
            return $this->execute(Command::of($script->readsOnly ? 'EVAL_RO' : 'EVAL', $script->source, ...$words));
        }
    }

    /**
     * What the server said about itself in the handshake; null before the
     * first call.
     *
     * @phpstan-impure
     */
    public function server(): ?ServerInfo
    {
        return $this->router->server();
    }

    /** Closes the connections; the next call opens new ones. */
    public function close(): void
    {
        $this->router->close();
    }

    /**
     * The read budget of the reply: the configured one plus the block time
     * of a blocking command, or none for a block time of 0 (ADR-009).
     *
     * @return array<int, int|null> as Connection::exchange() takes them
     */
    private function readBudgets(?int $block): array
    {
        return [0 => $block === 0 ? null : min($this->config->timeouts->readMs + ($block ?? 0), Deadline::LONGEST_MS)];
    }

    /**
     * Milliseconds to wait before the call runs again, or null when it ends
     * with $failure: its command may have run and the call may not run
     * twice, the node answered `READONLY` and the router has no other
     * primary to find (ADR-010), the policy says no, or the delay would
     * reach the deadline.
     */
    private function delayBeforeRetry(ExchangeFailure $failure, Deadline $operation): ?int
    {
        $diagnostics = $failure->diagnostics;
        $unknown = $diagnostics->execution !== Execution::NotSent && $diagnostics->execution !== Execution::Rejected;
        $policy = $this->config->retry;
        if ($unknown && !$diagnostics->idempotent || $failure instanceof ReadOnlyReplicaException && !$this->router->canFindAnotherPrimary() || !$policy->shouldRetry($failure, $diagnostics->attempt)) {
            return null;
        }

        $delay = $policy->delayMilliseconds($failure, $diagnostics->attempt);
        $remaining = $operation->remainingMilliseconds(hrtime(true));

        return $remaining === null || $delay < $remaining ? $delay : null;
    }

    /**
     * Runs $exchange until it succeeds, or until the failure is one not to
     * repeat, as the retry policy and the client's own rules decide
     * (§8.5); the router hears of each failure first, so the next attempt
     * goes where the topology now says (§7.4). The failure that ends it is
     * the last attempt's.
     *
     * @template T
     *
     * @param Closure(Attempt): T $exchange
     *
     * @return T
     *
     * @throws RedisException the last attempt's failure
     */
    private function retrying(Closure $exchange, Deadline $operation, Attempt $attempt): mixed
    {
        while (true) {
            try {
                return $exchange($attempt);
            } catch (ExchangeFailure $failure) {
                $this->router->failed($failure);
                $delay = $this->delayBeforeRetry(failure: $failure, operation: $operation) ?? throw $failure;
                usleep($delay * 1_000);
                $attempt = $attempt->next();
            }
        }
    }

    /**
     * Sends the commands and returns the reply to each with the connection
     * that read it: to the primary, or the node the attempt's preference
     * names, in one round trip; in a cluster, where the policies of
     * SPEC-001 §8.4 send them, every node's commands written before any
     * reply is read.
     *
     * @param non-empty-list<Command> $commands
     * @param array<int, int|null> $readBudgets as Connection::exchange() takes them
     *
     * @return list<array{Connection, Frame}>
     *
     * @throws RedisException a failure of a connection or of the router
     */
    private function sent(array $commands, Deadline $operation, array $readBudgets, Attempt $attempt): array
    {
        if ($this->cluster !== null) {
            return $this->cluster->exchange(commands: $commands, operation: $operation, readBudgets: $readBudgets, attempt: $attempt);
        }

        $connection = $this->router->reader($operation, $attempt);

        return array_map(static fn(Frame $frame): array => [$connection, $frame], $connection->exchange(commands: $commands, operation: $operation, readBudgets: $readBudgets, attempt: $attempt));
    }

    /**
     * Sends a transaction, or its `WATCH`, to the primary; in a cluster, to
     * the primary of the one slot of its keys and to the node a redirect
     * names (SPEC-001 §8.3).
     *
     * @param non-empty-list<Command> $commands
     *
     * @return array{Connection, list<Frame>, bool} the node that answered, its reply to each command, and whether it
     *                                              took them only after `ASKING`
     *
     * @throws KeysSpanSlotsException when the keys hash to different slots, before anything is sent
     * @throws RedisException
     */
    private function sentTogether(array $commands, Deadline $operation, Attempt $attempt): array
    {
        if ($this->cluster !== null) {
            return $this->cluster->together(commands: $commands, operation: $operation, attempt: $attempt);
        }

        $connection = $this->router->primary($operation, $attempt);

        return [$connection, $connection->exchange(commands: $commands, operation: $operation, attempt: $attempt), false];
    }

    /**
     * Sends a pipeline: the commands checked, given the key prefix, and
     * written together, with a read budget of its own for each blocking
     * one.
     *
     * @param list<Command> $commands
     */
    private function batch(array $commands, ?Deadline $deadline, bool $blocking): PipelineResult
    {
        if ($commands === []) {
            return PipelineResult::empty();
        }

        $blocks = $this->blocksOf(commands: $commands, deadline: $deadline, blocking: $blocking);
        $sent = array_map(fn(Command $command): Command => $this->prefix?->apply(command: $command, family: $this->family()) ?? $command, $commands);
        $operation = $deadline ?? Deadline::in(min($this->config->timeouts->operationMs + array_sum($blocks), Deadline::LONGEST_MS));
        $readBudgets = array_map(fn(int $block): ?int => $this->readBudgets($block)[0], $blocks);
        $attempt = new Attempt(idempotent: array_all($sent, fn(Command $command): bool => $this->readsOnly($command)), preference: $this->preferenceFor($sent));
        do {
            $replies = $this->retrying(
                exchange: fn(Attempt $attempt): array => $this->sent(commands: $sent, operation: $operation, readBudgets: $readBudgets, attempt: $attempt),
                operation: $operation,
                attempt: $attempt,
            );
            $attempt = $this->afterRefusals(commands: $sent, replies: $replies, attempt: $attempt, operation: $operation);
        } while ($attempt !== null);

        return $this->results(commands: $sent, replies: $replies);
    }

    /**
     * The attempt that runs a batch of reads again after a node refused
     * some of them for its own state, once the policy's delay has passed:
     * the router hears of each such node, so another one is asked. Null
     * when the replies stand: no node refused, the policy says no, or the
     * batch went to the primary, whose refusals keep their positions
     * (SPEC-001 §8.2).
     *
     * @param list<Command> $commands as sent
     * @param list<array{Connection, Frame}> $replies the reply to each, with the connection that read it
     */
    private function afterRefusals(array $commands, array $replies, Attempt $attempt, Deadline $operation): ?Attempt
    {
        $delay = null;
        foreach ($attempt->preference === ReadPreference::Primary ? [] : $replies as $index => [$connection, $reply]) {
            if (!self::isRefusalOfTheNode($reply)) {
                continue;
            }

            try {
                $connection->valueOf($commands[$index], $reply);
            } catch (ExchangeFailure $refusal) {
                $this->router->failed($refusal);
                $delay = $this->delayBeforeRetry($refusal, $operation);
                $attempt = new Attempt(number: $refusal->diagnostics->attempt + 1, idempotent: $attempt->idempotent, preference: $attempt->preference);
            }
        }

        if ($delay === null) {
            return null;
        }

        usleep($delay * 1_000);

        return $attempt;
    }

    /** Whether a reply refuses the command for the state of the node, which another node, or this one later, would take. */
    private static function isRefusalOfTheNode(Frame $reply): bool
    {
        return $reply->value instanceof ErrorReply && in_array(needle: $reply->value->code(), haystack: self::NODE_REFUSALS, strict: true);
    }

    /**
     * The block time of each blocking command of a batch, by position,
     * after refusing the commands the batch does not take.
     *
     * @param list<Command> $commands
     *
     * @return array<int, int>
     *
     * @throws CommandNotAllowedException|ArgumentRefusedException
     */
    private function blocksOf(array $commands, ?Deadline $deadline, bool $blocking): array
    {
        $blocks = [];
        foreach ($commands as $index => $command) {
            $this->admit($command);
            $block = $this->blockTimes->of($command);
            if ($block !== null) {
                $blocks[$index] = $blocking ? $block : throw CommandNotAllowedException::blocksInABatch($command->name);
            }
        }

        $forever = array_search(needle: 0, haystack: $blocks, strict: true);
        if ($forever !== false && $deadline?->isNone() !== true) {
            throw ArgumentRefusedException::blocksWithoutDeadline($commands[$forever]->name);
        }

        return $blocks;
    }

    /**
     * The replies of a batch as values, a refusal as an error at its
     * position, with what throws the exception of each refusal.
     *
     * @param list<Command> $commands as sent
     * @param list<array{Connection, Frame}> $replies the reply to each, with the connection that read it
     */
    private function results(array $commands, array $replies): PipelineResult
    {
        $values = array_map(
            fn(Command $command, array $reply): mixed => $reply[1]->value instanceof ErrorReply ? $reply[1]->value : $this->valueOf(connection: $reply[0], command: $command, reply: $reply[1]),
            $commands,
            $replies,
        );

        return new PipelineResult($values, static fn(int $position): mixed => $replies[$position][0]->valueOf($commands[$position], $replies[$position][1]));
    }

    /**
     * Sends `WATCH`, the key prefix on its keys, and returns the connection
     * and the socket that hold it, with whether the node takes the keys'
     * commands only after `ASKING`; null when the socket closed already.
     *
     * @return array{Connection, int, bool}|null
     *
     * @throws RedisException a failure of the connection
     */
    private function watched(Command $watch): ?array
    {
        $operation = Deadline::in($this->config->timeouts->operationMs);
        [$connection, $isAsking] = $this->retrying(
            exchange: function (Attempt $attempt) use ($watch, $operation): array {
                [$connection, $frames, $isAsking] = $this->sentTogether(commands: [$watch], operation: $operation, attempt: $attempt);
                $this->shape->ok($watch, $this->valueOf(connection: $connection, command: $watch, reply: $frames[0]));

                return [$connection, $isAsking];
            },
            operation: $operation,
            attempt: new Attempt(idempotent: true),
        );
        $session = $connection->session();

        return $session === null ? null : [$connection, $session, $isAsking];
    }

    /**
     * Sends `UNWATCH` on the socket that holds the `WATCH`, when it still
     * does; a closed one took the `WATCH` with it.
     *
     * @param array{Connection, int, bool} $session the connection and the socket watched() returned
     *
     * @throws RedisException a failure of the connection
     */
    private function unwatched(array $session): void
    {
        [$connection, $socket] = $session;
        $unwatch = Command::of('UNWATCH');
        $replies = $connection->exchangeOn(session: $socket, commands: [$unwatch], operation: Deadline::in($this->config->timeouts->operationMs));
        if ($replies !== null) {
            $this->shape->ok($unwatch, $this->valueOf(connection: $connection, command: $unwatch, reply: $replies[0]));
        }
    }

    /**
     * The commands to queue, checked as a batch checks them and given the
     * key prefix.
     *
     * @param iterable<Command> $commands
     *
     * @return list<Command>
     *
     * @throws CommandNotAllowedException|KeysUnknownException
     */
    private function queued(iterable $commands): array
    {
        $queued = [];
        foreach ($commands as $command) {
            $queued[] = $command;
        }

        $this->blocksOf(commands: $queued, deadline: null, blocking: false);

        return array_map(fn(Command $command): Command => $this->prefix?->apply(command: $command, family: $this->family()) ?? $command, $queued);
    }

    /**
     * Sends `MULTI`, the queued commands and `EXEC` in one round trip and
     * reads what `EXEC` says.
     *
     * @param list<Command> $queued as sent
     * @param array{Connection, int, bool}|null $watching what watched() returned, the connection and the socket that
     *                                                    alone may run the transaction, or null when nothing is watched
     *
     * @throws TransactionDiscardedException when the server refused a queued command
     * @throws RedisException a failure of the connection
     */
    private function committed(array $queued, ?array $watching): TransactionResult
    {
        $exec = Command::of('EXEC');
        $batch = [Command::of('MULTI'), ...$queued, $exec];
        $operation = Deadline::in($this->config->timeouts->operationMs);
        $taken = $watching !== null
            ? $this->sentAfterWatch(batch: $batch, watching: $watching, operation: $operation)
            : $this->retrying(
                exchange: fn(Attempt $attempt): array => $this->taken($batch, $this->sentTogether(commands: $batch, operation: $operation, attempt: $attempt)),
                operation: $operation,
                attempt: new Attempt(),
            );
        if ($taken === null) {
            return TransactionResult::aborted();
        }

        [$connection, $frames] = $taken;
        foreach (array_slice(array: $frames, offset: 1, length: count($queued)) as $index => $frame) {
            if ($frame->value instanceof ErrorReply) {
                $connection->discarded(refused: $queued[$index], error: $frame->value);
            }
        }

        $replies = $this->shape->execReplies(exec: $exec, value: $connection->valueOf($exec, $frames[count($queued) + 1] ?? new Frame(null, FrameKind::Reply)), queued: count($queued));

        return $replies === null
            ? TransactionResult::aborted()
            : TransactionResult::committed($this->results(commands: $queued, replies: array_map(static fn(mixed $reply): array => [$connection, new Frame($reply, FrameKind::Reply)], $replies)));
    }

    /**
     * Sends a transaction on the socket that holds its `WATCH`, once; null
     * with nothing run when that socket closed, which took the `WATCH` with
     * it, or when the slot of its keys moved since, which leaves the
     * `WATCH` behind. The router hears of a failure, for the next call.
     *
     * @param non-empty-list<Command> $batch `MULTI`, the queued commands and `EXEC`
     * @param array{Connection, int, bool} $watching what watched() returned
     *
     * @return array{Connection, list<Frame>}|null
     *
     * @throws RedisException a failure of the connection, or the node's refusal of the whole
     */
    private function sentAfterWatch(array $batch, array $watching, Deadline $operation): ?array
    {
        [$connection, $session, $isAsking] = $watching;
        $asking = $isAsking ? [Command::of('ASKING')] : [];
        try {
            $replies = $connection->exchangeOn(session: $session, commands: [...$asking, ...$batch], operation: $operation);
            if ($replies === null) {
                return null;
            }

            $frames = array_slice(array: $replies, offset: count($asking));
            if ($this->cluster?->isRedirected(frames: $frames, from: $connection, operation: $operation) === true) {
                return null;
            }

            return $this->taken($batch, [$connection, $frames, $isAsking]);
        } catch (ExchangeFailure $failure) {
            $this->router->failed($failure);

            throw $failure;
        }
    }

    /**
     * The replies to a transaction the server took as one. A queued command
     * that answers a value ran outside it, since `MULTI` was refused: that
     * is RD_4652, and never sent again. When the first refusal is for the
     * state of the node, it is thrown as `execute()` throws it, so the call
     * may run again (§8.5).
     *
     * @param non-empty-list<Command> $batch `MULTI`, the queued commands and `EXEC`
     * @param array{Connection, list<Frame>, bool} $answer the node, and its reply to each command
     *
     * @return array{Connection, list<Frame>}
     *
     * @throws RedisException
     */
    private function taken(array $batch, array $answer): array
    {
        [$connection, $frames] = $answer;
        foreach (array_slice(array: $frames, offset: 1, length: count($batch) - 2) as $index => $frame) {
            if (!$frame->value instanceof ErrorReply) {
                $this->shape->queued($batch[$index + 1], $frame->value);
            }
        }

        foreach ($frames as $index => $frame) {
            if (!$frame->value instanceof ErrorReply) {
                continue;
            }

            if (self::isRefusalOfTheNode($frame)) {
                $connection->valueOf($batch[$index], $frame);
            }

            break;
        }

        return [$connection, $frames];
    }

    /**
     * The value of the reply to $command (ADR-004), without the key prefix
     * on the keys it names.
     *
     * @throws RedisException the exception of an error reply, or a key outside the prefix
     */
    private function valueOf(Connection $connection, Command $command, Frame $reply): mixed
    {
        if ($this->prefix === null) {
            return $connection->valueOf($command, $reply);
        }

        return $this->prefix->strip(command: $command, reply: $connection->valueOf($command, $reply), node: $connection->node());
    }

    /** Whether the catalog says the command only reads: flagged READONLY, every key read-only (ADR-006). */
    private function readsOnly(Command $command): bool
    {
        return $this->catalog->resolve(argv: $command->words(), family: $this->family())?->isReadOnly() === true;
    }

    /**
     * The nodes that may answer these commands, sent as one: those of the
     * configuration's preference when a replica may answer every one of
     * them (ReplicaReads), else the primary, so a batch that writes reads
     * its own writes, and so does a transaction that watches keys while it
     * is built (ADR-013).
     *
     * @param list<Command> $commands as sent
     */
    private function preferenceFor(array $commands): ReadPreference
    {
        $preference = $this->config->readPreference;
        if ($preference === ReadPreference::Primary || $this->watches->isOpen()) {
            return ReadPreference::Primary;
        }

        return array_all($commands, fn(Command $command): bool => $this->replicaReads->allows($command)) ? $preference : ReadPreference::Primary;
    }

    /** The family the server named in the handshake, whose catalog names its commands; Redis before the first. */
    private function family(): ServerFamily
    {
        return $this->router->server()?->family() ?? ServerFamily::Redis;
    }

    /** Refuses, before sending it, a command `execute()` does not run. */
    private function admit(Command $command): void
    {
        if (in_array(needle: $command->name, haystack: self::PUB_SUB, strict: true)) {
            throw CommandNotAllowedException::subscribesOutsideTheSubscriber($command->name);
        }

        if (in_array(needle: $command->name, haystack: self::CONNECTION_STATE, strict: true)) {
            throw CommandNotAllowedException::changesTheConnection($command->name);
        }

        if (in_array(needle: $command->name, haystack: self::NODE_CHOICE, strict: true)) {
            throw CommandNotAllowedException::choosesTheNode($command->name);
        }

        if (in_array(needle: $command->name, haystack: self::REPLY_COUNT, strict: true) || $command->name === 'CLIENT' && strtoupper($command->words()[1] ?? '') === 'REPLY') {
            throw CommandNotAllowedException::changesTheReplies($command->name);
        }

        if (in_array(needle: $command->name, haystack: self::TRANSACTION, strict: true)) {
            throw CommandNotAllowedException::belongsToTheTransaction($command->name);
        }
    }
}
