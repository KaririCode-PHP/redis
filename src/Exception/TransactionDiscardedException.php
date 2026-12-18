<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4678: the server discarded the transaction at `EXEC` because it
 * refused a command while queueing it (`EXECABORT`); nothing ran.
 *
 * A defect of the calling code: the Configuration family (ADR-027,
 * ADR-014).
 *
 * Preconditions: built only through the named constructor, where the
 * error reply was read; the diagnostics carry the server's words with any
 * repeated argument cut (errata E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         $client->get('session:42');
 *     } catch (TransactionDiscardedException $e) {
 *         $e->diagnostics->serverError; // the server's words
 *     }
 *
 * References: ADR-007; ADR-027; SPEC-001 §9.1, §9.2, §9.3; redis.io
 * "Redis error handling".
 *
 * @api
 */
final class TransactionDiscardedException extends ConfigurationFailure implements ExchangeFailure
{
    /** What the client knew of the exchange the server refused. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::TransactionDiscarded, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function byServer(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The server discarded the transaction because a queued command was refused.');
    }
}
