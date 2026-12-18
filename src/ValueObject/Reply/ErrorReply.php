<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject\Reply;

use KaririCode\Redis\Exception\RedisCode;

/**
 * An error reply the server sent inside a larger reply (an element of
 * `EXEC`, a command of a pipeline), kept as a value at its position instead
 * of being thrown; a whole-reply error is turned into an exception by the
 * connection (ADR-004, ADR-007). `code()` is the mapping of SPEC-001 §9.2:
 * the first word selects the code, and for `ERR` the message does.
 *
 * Preconditions: `prefix` is the first word of the message (`WRONGTYPE`,
 * `ERR`, `MOVED`), by the protocol's convention.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\RedisCode;
 * use KaririCode\Redis\ValueObject\Reply\ErrorReply;
 *
 * $error = ErrorReply::parse("ERR unknown command 'FLUSHALLL', with args beginning with: ");
 * assert($error->prefix === 'ERR' && $error->code() === RedisCode::CommandRejected);
 * assert($error->withoutArguments() === 'ERR unknown command …');
 * ```
 *
 * References: RESP3 specification ("Simple error", "Blob error"); redis.io
 * "Redis error handling"; ADR-004; ADR-007; SPEC-001 §9.2.
 *
 * @api
 */
final readonly class ErrorReply
{
    /** `ERR` messages of a command the server would not run as written: the caller must change it. */
    private const array REJECTIONS = [
        'unknown command', 'unknown subcommand', 'wrong number of arguments', 'syntax error',
        'is not an integer or out of range', 'db index is out of range', 'select is not allowed in cluster mode',
    ];

    public function __construct(
        public string $prefix,
        public string $message,
    ) {}

    /** The error as the server wrote it, its first word taken as the prefix. */
    public static function parse(string $text): self
    {
        $space = strpos($text, ' ');

        return new self($space === false ? $text : substr(string: $text, offset: 0, length: $space), $text);
    }

    /** True when the error's first word is the given prefix, compared exactly. */
    public function is(string $prefix): bool
    {
        return $this->prefix === $prefix;
    }

    /** The code SPEC-001 §9.2 maps this error to; `ServerError` for one it does not list. */
    public function code(): RedisCode
    {
        return match ($this->prefix) {
            'ERR' => $this->codeOfErr(),
            'WRONGTYPE' => RedisCode::WrongType,
            'NOAUTH' => RedisCode::NotAuthenticated,
            'WRONGPASS' => RedisCode::WrongCredentials,
            'NOPERM' => RedisCode::PermissionDenied,
            'OOM' => RedisCode::OutOfMemory,
            'LOADING' => RedisCode::ServerLoading,
            'BUSY' => RedisCode::ScriptBusy,
            'READONLY' => RedisCode::ReadOnlyReplica,
            'MASTERDOWN' => RedisCode::MasterDown,
            'CLUSTERDOWN' => RedisCode::ClusterDown,
            'TRYAGAIN' => RedisCode::TryAgain,
            'CROSSSLOT' => RedisCode::CrossSlot,
            'MISCONF' => RedisCode::PersistenceFailed,
            'NOREPLICAS' => RedisCode::NotEnoughReplicas,
            'NOSCRIPT' => RedisCode::ScriptNotFound,
            'EXECABORT' => RedisCode::TransactionDiscarded,
            'BUSYGROUP' => RedisCode::GroupExists,
            'NOGROUP' => RedisCode::GroupNotFound,
            'BUSYKEY' => RedisCode::KeyExists,
            'NOPROTO' => RedisCode::ProtocolUnsupported,
            'DENIED' => RedisCode::ProtectedMode,
            'MOVED', 'ASK' => RedisCode::ClusterRedirectUnexpected,
            default => RedisCode::ServerError,
        };
    }

    /**
     * The error as the server wrote it, cut at its first quotation mark:
     * the server quotes what it repeats of the command (`unknown command
     * 'X', with args beginning with: 'Y'`), and an argument may be a secret
     * (errata E-047). A cut is marked with an ellipsis.
     */
    public function withoutArguments(): string
    {
        $quote = strcspn($this->message, '\'"');
        if ($quote === strlen($this->message)) {
            return $this->message;
        }

        return rtrim(substr(string: $this->message, offset: 0, length: $quote)) . ' …';
    }

    /** `ERR` is the generic prefix: its message selects the code (SPEC-001 §9.2). */
    private function codeOfErr(): RedisCode
    {
        $text = strtolower($this->message);

        return match (true) {
            array_any(self::REJECTIONS, static fn(string $rejection): bool => str_contains($text, $rejection)) => RedisCode::CommandRejected,
            str_contains($text, 'max number of clients reached') => RedisCode::MaxClientsReached,
            str_contains($text, 'invalid password'), str_contains($text, 'no password is set'), str_contains($text, 'without any password configured') => RedisCode::WrongCredentials,
            default => RedisCode::ServerError,
        };
    }
}
