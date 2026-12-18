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
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\MasterDownException;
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
 * connection of its own; the one to the old address is already closed.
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
 * Thread-safety: holds a connection and the Sentinels' order; one per
 * process and caller, as its client.
 *
 * Side effects: network I/O to the Sentinels, on a connection per question
 * closed after the answer, and to the primary; a pause of 250 ms while a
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
 * $router = new SentinelRouter(new ClientConfig($service), $service, static function () use (&$replies): RecordedTransport {
 *     return new RecordedTransport(incoming: [array_shift($replies) ?? '']);
 * });
 *
 * assert($router->primary(Deadline::in(1_000), new Attempt())->node() === '10.0.0.5:6379');
 * assert($router->canFindAnotherPrimary());
 * ```
 *
 * References: ADR-010; SPEC-001 §7.2, §7.4, §9.1 (RD_4730, RD_4731,
 * RD_4732), §15 (S10, S11, S12); redis.io, "Sentinel client spec".
 *
 * @internal
 */
final class SentinelRouter implements Router
{
    /** The pause before asking the Sentinels again when the node they named answered another role (SPEC-001 §7.2). */
    private const int ROLE_PAUSE_MS = 250;

    /** Replies from a node that is not, or not yet, the primary: the Sentinels are asked again (SPEC-001 §7.4). */
    private const array DEMOTED = [ReadOnlyReplicaException::class, ServerLoadingException::class, MasterDownException::class];

    /** @var list<Endpoint> the Sentinels in the order to ask them, the last that named a primary first */
    private array $sentinels;

    /** The connection to the primary the Sentinels named last. */
    private ?Connection $primary = null;

    /** @var Closure(int): void */
    private readonly Closure $pause;

    /**
     * @param ClientConfig $config the client's configuration, whose options the primary's connection takes
     * @param Closure(): Transport $transports makes the transport of each socket, a Sentinel's included
     * @param (Closure(int): void)|null $pause waits the milliseconds given; usleep() unless a test counts the pauses
     */
    public function __construct(
        private readonly ClientConfig $config,
        private readonly SentinelService $service,
        private readonly Closure $transports,
        ?Closure $pause = null,
    ) {
        $this->sentinels = $service->sentinels;
        $this->pause = $pause ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1_000);
        };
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
        if ($current !== null && $current->tidy() === ConnectionState::Ready) {
            return $current;
        }

        while (true) {
            $connection = $this->connectionTo($this->address($operation, $attempt));
            try {
                $connection->open($operation, $attempt);

                return $connection;
            } catch (RoleMismatchException $mismatch) {
                $this->waitForTheFailover(mismatch: $mismatch, operation: $operation);
            }
        }
    }

    /** Closes the connection on `READONLY`, `LOADING` or `MASTERDOWN`, so the next attempt asks the Sentinels again. */
    #[\Override]
    public function failed(ExchangeFailure $failure): void
    {
        if (in_array(needle: $failure::class, haystack: self::DEMOTED, strict: true)) {
            $this->primary?->close();
        }
    }

    /** Always: after a failover the Sentinels name another node (ADR-010). */
    #[\Override]
    public function canFindAnotherPrimary(): bool
    {
        return true;
    }

    #[\Override]
    public function server(): ?ServerInfo
    {
        return $this->primary?->server();
    }

    #[\Override]
    public function close(): void
    {
        $this->primary?->close();
    }

    /**
     * Steps 1 and 2 of SPEC-001 §7.2: the address of the primary from the
     * first Sentinel that knows the service, which then moves to the front.
     * The last Sentinel's silence is RD_4730 when none said `null` before
     * it; any `null` makes the end RD_4731.
     *
     * @throws SentinelUnreachableException|SentinelMasterUnknownException|RedisException
     */
    private function address(Deadline $operation, Attempt $attempt): Endpoint
    {
        $unknown = false;
        $last = array_key_last($this->sentinels);
        foreach ($this->sentinels as $position => $sentinel) {
            try {
                $address = $this->ask(sentinel: $sentinel, operation: $operation, attempt: $attempt);
            } catch (ExchangeFailure $failure) {
                $this->skip(failure: $failure, ends: $position === $last && !$unknown, attempt: $attempt);

                continue;
            }

            if ($address === null) {
                $unknown = true;

                continue;
            }

            $others = $this->sentinels;
            unset($others[$position]);
            $this->sentinels = [$sentinel, ...$others];

            return $address;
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
        if (!self::isUnanswered($failure)) {
            throw $failure;
        }

        if ($ends) {
            throw SentinelUnreachableException::noneAnswered($this->unreachable(silence: $failure, attempt: $attempt));
        }
    }

    /**
     * Asks $sentinel for the address of the service's primary, on a
     * connection of its own that closes after the answer: null when the
     * Sentinel knows no primary of the service.
     *
     * @throws RedisException
     */
    private function ask(Endpoint $sentinel, Deadline $operation, Attempt $attempt): ?Endpoint
    {
        $connection = new Connection($this->config->atSentinel(sentinel: $sentinel, credentials: $this->service->credentials), $this->transports);
        $question = Command::of('SENTINEL', 'get-master-addr-by-name', $this->service->name);
        try {
            $reply = $connection->exchange(commands: [$question], operation: $operation, attempt: $attempt)[0];

            return new ReplyShape($connection->node())->primaryAddress($question, $connection->valueOf($question, $reply));
        } finally {
            $connection->close();
        }
    }

    /**
     * The connection to $address: the one held when the Sentinels name the
     * same node, else a new one that checks `ROLE` answers `master`.
     */
    private function connectionTo(Endpoint $address): Connection
    {
        if ($this->primary === null || $this->primary->node() !== $address->label()) {
            $this->primary = Connection::checkingRole(config: $this->config->atNode($address), transports: $this->transports, role: 'master');
        }

        return $this->primary;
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

        ($this->pause)(self::ROLE_PAUSE_MS);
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

    /**
     * Whether $failure means the Sentinel did not answer: anything but an
     * error reply, a reply of another shape, or the operation's deadline.
     */
    private static function isUnanswered(ExchangeFailure $failure): bool
    {
        $execution = $failure->diagnostics->execution;

        return !$failure instanceof OperationDeadlineExceededException && $execution !== Execution::Rejected && $execution !== Execution::Executed;
    }
}
