<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Connection;

use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Enum\NodeRole;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;

/**
 * The plan of a connection's first round trip (SPEC-001 §4.5, ADR-004):
 * `HELLO 3` with the credentials and the client name, the library's name
 * and version, and `SELECT` when the database is not 0, all in one
 * pipeline; and the RESP2 plan, for a server that cannot switch or a
 * configuration that pins RESP2: `AUTH`, `CLIENT SETNAME`, then the same.
 * A persistent socket may be one an earlier request used, so its round trip
 * starts with `RESET`, which returns the socket to the state of a new one
 * (SPEC-001 §6.2). A node a Sentinel named also answers `ROLE`, last in
 * the same round trip, so the client never sends a command to a node of
 * another role (SPEC-001 §7.2); a replica of a cluster gets `READONLY`
 * there, or it would redirect every read (§7.3). It only plans and reads
 * replies; the connection exchanges them.
 *
 * Preconditions: none; the configuration was checked when it was built.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Core\Connection\Handshake;
 * use KaririCode\Redis\ValueObject\Endpoint;
 *
 * $plan = new Handshake(new ClientConfig(endpoint: Endpoint::tcp('127.0.0.1'), database: 2, clientName: 'worker-1'));
 * $names = array_map(static fn($command) => implode(' ', array_slice($command->words(), 0, 3)), $plan->commands());
 * assert($names === ['HELLO 3 SETNAME', 'CLIENT SETINFO LIB-NAME', 'CLIENT SETINFO LIB-VER', 'SELECT 2']);
 * ```
 *
 * References: redis.io "HELLO", "CLIENT SETINFO", "AUTH", "RESET", "ROLE",
 * "READONLY"; ADR-004; ADR-008; ADR-013; ADR-016; SPEC-001 §4.5, §6.2.
 *
 * @internal
 */
final readonly class Handshake
{
    /** The name `CLIENT SETINFO LIB-NAME` gives the server. */
    public const string LIBRARY_NAME = 'kariricode-redis';

    /** The version `CLIENT SETINFO LIB-VER` gives the server: the next release while it is unreleased. */
    public const string LIBRARY_VERSION = '1.0.0-dev';

    /** The link states of a replica that holds a whole copy: up to date, or as its primary left it when it went away. */
    private const array LINKS_WITH_A_COPY = ['connected', 'connect', 'connecting'];

    public function __construct(
        private ClientConfig $config,
        private NodeRole $role = NodeRole::Any,
    ) {}

    /** True when the first round trip asks for RESP3 with `HELLO 3`. */
    public function asksForResp3(): bool
    {
        return $this->config->protocol !== Protocol::Resp2;
    }

    /** True when the first round trip starts with `RESET`: the socket persists across requests. */
    public function resets(): bool
    {
        return $this->config->persistent;
    }

    /**
     * The commands of the first round trip.
     *
     * @return non-empty-list<Command>
     */
    public function commands(): array
    {
        $plan = $this->asksForResp3() ? [$this->hello(), ...$this->identity()] : $this->resp2();

        return $this->resets() ? [Command::of('RESET'), ...$plan] : $plan;
    }

    /**
     * True when the reply to `RESET` means the server does not know the
     * command (before 6.2): an unknown-command error that names `RESET`,
     * in the quotes of 7.0 and later or the backticks before.
     */
    public function cannotReset(Frame $reset): bool
    {
        return $reset->value instanceof ErrorReply
            && $reset->value->is('ERR')
            && preg_match('/\AERR unknown command [\'`]reset[\'`]/i', $reset->value->message) === 1;
    }

    /**
     * The commands of the RESP2 round trip, after `HELLO 3` failed.
     *
     * @return non-empty-list<Command>
     */
    public function fallback(): array
    {
        return $this->resp2();
    }

    /**
     * True when the reply to `HELLO 3` means the server cannot switch: it
     * answered `NOPROTO`, or does not know `HELLO` (before 6.0).
     */
    public function cannotSwitch(Frame $hello): bool
    {
        return $hello->value instanceof ErrorReply
            && ($hello->value->is('NOPROTO') || $hello->value->is('ERR') && str_contains(strtolower($hello->value->message), 'unknown command'));
    }

    /**
     * Whether the reply to `ROLE` is the one of the node's role: `master`
     * for a primary; for a replica, `slave` with a link that shows a whole
     * copy of the data. One still making its first copy (`handshake`,
     * `sync`) answers reads from an empty data set.
     *
     * @param string $role the first word of the reply
     * @param string $link the state of a replica's link to its primary; empty for another role
     */
    public function isAnsweredBy(string $role, string $link): bool
    {
        return $this->role === NodeRole::Replica
            ? $role === 'slave' && in_array(needle: $link, haystack: self::LINKS_WITH_A_COPY, strict: true)
            : $role === 'master';
    }

    /** True for a command whose error the handshake ignores: `CLIENT SETINFO`, which servers before 7.2 lack. */
    public function isOptional(Command $command): bool
    {
        return $command->name === 'CLIENT' && ($command->arguments[0] ?? null) === 'SETINFO';
    }

    private function hello(): Command
    {
        $arguments = [3];
        $credentials = $this->config->credentials;
        if ($credentials !== null) {
            array_push($arguments, 'AUTH', $credentials->username, $credentials->secret);
        }

        if ($this->config->clientName !== '') {
            array_push($arguments, 'SETNAME', $this->config->clientName);
        }

        return Command::of('HELLO', ...$arguments);
    }

    /**
     * `AUTH` takes the user name only when it is not the default user, the
     * form servers before 6.0 accept.
     *
     * @return non-empty-list<Command>
     */
    private function resp2(): array
    {
        $commands = [];
        $credentials = $this->config->credentials;
        if ($credentials !== null) {
            $commands[] = $credentials->username === 'default'
                ? Command::of('AUTH', $credentials->secret)
                : Command::of('AUTH', $credentials->username, $credentials->secret);
        }

        if ($this->config->clientName !== '') {
            $commands[] = Command::of('CLIENT', 'SETNAME', $this->config->clientName);
        }

        return [...$commands, ...$this->identity()];
    }

    /**
     * The library's name and version, `SELECT` when the database is not
     * 0, and what the node's role adds.
     *
     * @return non-empty-list<Command>
     */
    private function identity(): array
    {
        $commands = [
            Command::of('CLIENT', 'SETINFO', 'LIB-NAME', self::LIBRARY_NAME),
            Command::of('CLIENT', 'SETINFO', 'LIB-VER', self::LIBRARY_VERSION),
        ];
        if ($this->config->database !== 0) {
            $commands[] = Command::of('SELECT', $this->config->database);
        }

        return match ($this->role) {
            NodeRole::Any => $commands,
            NodeRole::Primary, NodeRole::Replica => [...$commands, Command::of('ROLE')],
            NodeRole::ClusterReplica => [...$commands, Command::of('READONLY')],
        };
    }
}
