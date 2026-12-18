<?php

declare(strict_types=1);

namespace KaririCode\Redis;

use Closure;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Contract\Transport;
use KaririCode\Redis\Core\Catalog\BlockTime;
use KaririCode\Redis\Core\Connection\Connection;
use KaririCode\Redis\Core\Connection\StreamTransport;
use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\RedisException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\ServerInfo;

/**
 * The client of one Redis or Valkey server (SPEC-001 §7.1, §8.1). It runs
 * any command with `execute()` over one connection, opened by the first
 * call, and returns the reply in the model of ADR-004, a missing value as
 * null and an error as the exception of its code.
 *
 * Every call has one deadline (ADR-009), the configured operation budget or
 * the one the caller passes, and it bounds the connect, the handshake and
 * the reply together. A blocking command adds its block time to its reply's
 * read budget and to the default deadline, so `BLPOP jobs 30` waits thirty
 * seconds while a dead node still fails any other command within the read
 * budget; a block time of 0 waits without end and needs `Deadline::none()`.
 *
 * Preconditions: `execute()` refuses, before sending them, Pub/Sub (it holds
 * a connection of its own, ADR-018), the commands that change what the
 * client keeps for its connection (`SELECT`, `AUTH`, `HELLO`, `RESET`,
 * `QUIT`: set them in `ClientConfig`), and those that change how many
 * replies the server sends (`MONITOR`, `SYNC`, `PSYNC`, `CLIENT REPLY`).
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
 * References: ADR-004; ADR-008; ADR-009; ADR-018; ADR-026; SPEC-001 §6.3,
 * §7.1, §8.1.
 *
 * @api
 */
final readonly class Client
{
    /** Pub/Sub, which the subscriber of ADR-018 runs on a connection of its own. */
    private const array PUB_SUB = ['SUBSCRIBE', 'PSUBSCRIBE', 'SSUBSCRIBE', 'UNSUBSCRIBE', 'PUNSUBSCRIBE', 'SUNSUBSCRIBE'];

    /** Commands that change what the client keeps for its connection, which the handshake sets. */
    private const array CONNECTION_STATE = ['SELECT', 'AUTH', 'HELLO', 'RESET', 'QUIT'];

    /** Commands after which the server no longer sends one reply per command. */
    private const array REPLY_COUNT = ['MONITOR', 'SYNC', 'PSYNC'];

    private Connection $connection;

    private BlockTime $blockTimes;

    /**
     * @param (Closure(): Transport)|null $transports makes the transport of each connection; a StreamTransport by default
     */
    public function __construct(
        private ClientConfig $config,
        ?Closure $transports = null,
    ) {
        $this->connection = new Connection($config, $transports ?? static fn(): Transport => new StreamTransport());
        $this->blockTimes = new BlockTime();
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
     * Runs one command and returns the value of its reply (ADR-004).
     *
     * @param Deadline|null $deadline the deadline of the whole call; the configured operation budget, plus a block time, by default
     *
     * @throws CommandNotAllowedException when execute() does not run the command
     * @throws ArgumentRefusedException when a block time of 0 comes without Deadline::none()
     * @throws RedisException a failure of the connection, or the exception of the server's error reply
     */
    public function execute(Command $command, ?Deadline $deadline = null): mixed
    {
        $this->admit($command);
        $block = $this->blockTimes->of($command);
        if ($block === 0 && $deadline?->isNone() !== true) {
            throw ArgumentRefusedException::blocksWithoutDeadline($command->name);
        }

        $timeouts = $this->config->timeouts;
        $operation = $deadline ?? Deadline::in(min($timeouts->operationMs + ($block ?? 0), Deadline::LONGEST_MS));
        $readBudgets = $block === null ? [] : [0 => $block === 0 ? null : min($timeouts->readMs + $block, Deadline::LONGEST_MS)];
        $reply = $this->connection->exchange(commands: [$command], operation: $operation, readBudgets: $readBudgets)[0];

        return $this->connection->valueOf($command, $reply);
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
