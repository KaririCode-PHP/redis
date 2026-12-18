<?php

declare(strict_types=1);

namespace KaririCode\Redis;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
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
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Idempotent;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\KeysUnknownException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\ServerInfo;

/**
 * The client of one Redis or Valkey server (SPEC-001 §7.1, §8.1). It runs
 * any command with `execute()` over one connection, opened by the first
 * call, and returns the reply in the model of ADR-004, a missing value as
 * null and an error as the exception of its code. The typed commands of
 * ADR-026 (`StringCommands`, `KeyCommands`, `HashCommands`,
 * `ListCommands`, `SetCommands`, `SortedSetCommands`, `ServerCommands`)
 * check their arguments before sending and read one documented shape, the
 * same in RESP2 and RESP3.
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
 * `Idempotent::Yes`, and, with no topology to rediscover, it surfaces
 * `READONLY` (ADR-010). The failure that ends a call is the last one, its
 * diagnostics counting the attempts.
 *
 * With a key prefix (ADR-015), every key a command names takes it and
 * every key a reply names loses it; `SCAN` lists only the prefix's keys,
 * and a command the catalog does not know needs its keys marked with `Key`.
 *
 * Preconditions: `execute()` refuses, before sending them, Pub/Sub (it holds
 * a connection of its own, ADR-018), the commands that change what the
 * client keeps for its connection (`SELECT`, `AUTH`, `HELLO`, `RESET`,
 * `QUIT`: set them in `ClientConfig`), and those that change how many
 * replies the server sends (`MONITOR`, `SYNC`, `PSYNC`, `CLIENT REPLY`);
 * under a prefix, those that reach beyond it (`FLUSHDB`, `FLUSHALL`,
 * `DBSIZE`, `KEYS`, `RANDOMKEY`).
 *
 * Thread-safety: one per process and caller; after `fork()` the child's
 * first call opens a connection of its own (ADR-008).
 *
 * Side effects: network I/O.
 *
 * Example:
 *     $client = Client::fromDsn('redis://cache.internal:6379/0');
 *     $client->execute(Command::of('SET', 'greeting', 'hello'));      // 'OK'
 *     $client->execute(Command::of('GET', 'greeting'));               // 'hello'
 *     $client->execute(Command::of('GET', 'missing'));                // null
 *     $client->execute(Command::of('BLPOP', 'jobs', 0), Deadline::none()); // waits for a job
 *
 * References: ADR-004; ADR-008; ADR-009; ADR-010; ADR-012; ADR-015;
 * ADR-018; ADR-026; SPEC-001 §6.3, §7.1, §8.1, §8.5, §13.6.
 *
 * @api
 */
final readonly class Client implements StringCommands, KeyCommands, HashCommands, ListCommands, SetCommands, SortedSetCommands, ServerCommands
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

    /** Commands after which the server no longer sends one reply per command. */
    private const array REPLY_COUNT = ['MONITOR', 'SYNC', 'PSYNC'];

    private Connection $connection;

    private BlockTime $blockTimes;

    private CommandCatalog $catalog;

    private ?KeyPrefix $prefix;

    private ReplyShape $shape;

    /**
     * @param (Closure(): Transport)|null $transports makes the transport of each connection; a StreamTransport by default
     */
    public function __construct(
        private ClientConfig $config,
        ?Closure $transports = null,
    ) {
        $this->connection = new Connection($config, $transports ?? static fn(): Transport => new StreamTransport());
        $this->blockTimes = new BlockTime();
        $this->catalog = new CommandCatalog();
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
        $attempt = new Attempt(idempotent: $idempotent === Idempotent::Yes || $this->readsOnly($sent));

        while (true) {
            try {
                $reply = $this->connection->exchange(commands: [$sent], operation: $operation, readBudgets: $readBudgets, attempt: $attempt)[0];

                return $this->valueOf(command: $sent, reply: $reply);
            } catch (ExchangeFailure $failure) {
                $delay = $this->delayBeforeRetry(failure: $failure, operation: $operation) ?? throw $failure;
                usleep($delay * 1_000);
                $attempt = $attempt->next();
            }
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
        return $this->connection->server();
    }

    /** Closes the connection; the next call opens a new one. */
    public function close(): void
    {
        $this->connection->close();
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
     * twice, the node answered `READONLY` and a standalone client has no
     * primary to find (ADR-010), the policy says no, or the delay would
     * reach the deadline.
     */
    private function delayBeforeRetry(ExchangeFailure $failure, Deadline $operation): ?int
    {
        $diagnostics = $failure->diagnostics;
        $unknown = $diagnostics->execution !== Execution::NotSent && $diagnostics->execution !== Execution::Rejected;
        $policy = $this->config->retry;
        if ($unknown && !$diagnostics->idempotent || $failure instanceof ReadOnlyReplicaException || !$policy->shouldRetry($failure, $diagnostics->attempt)) {
            return null;
        }

        $delay = $policy->delayMilliseconds($failure, $diagnostics->attempt);
        $remaining = $operation->remainingMilliseconds(hrtime(true));

        return $remaining === null || $delay < $remaining ? $delay : null;
    }

    /**
     * The value of the reply to $command (ADR-004), without the key prefix
     * on the keys it names.
     *
     * @throws RedisException the exception of an error reply, or a key outside the prefix
     */
    private function valueOf(Command $command, Frame $reply): mixed
    {
        if ($this->prefix === null) {
            return $this->connection->valueOf($command, $reply);
        }

        return $this->prefix->strip(command: $command, reply: $this->connection->valueOf($command, $reply), node: $this->config->endpoint->label());
    }

    /** Whether the catalog says the command only reads: flagged READONLY, every key read-only (ADR-006). */
    private function readsOnly(Command $command): bool
    {
        return $this->catalog->resolve(argv: $command->words(), family: $this->family())?->isReadOnly() === true;
    }

    /** The family the server named in the handshake, whose catalog names its commands; Redis before the first. */
    private function family(): ServerFamily
    {
        return $this->connection->server()?->family() ?? ServerFamily::Redis;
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

        if (in_array(needle: $command->name, haystack: self::REPLY_COUNT, strict: true) || $command->name === 'CLIENT' && strtoupper($command->words()[1] ?? '') === 'REPLY') {
            throw CommandNotAllowedException::changesTheReplies($command->name);
        }
    }
}
