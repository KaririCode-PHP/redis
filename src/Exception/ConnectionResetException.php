<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4627: the connection broke while the client wrote to it, a reset or
 * a broken pipe. The commands written whole before it may have run; a
 * command cut short never runs.
 *
 * A fault of the dependency or of the network between: the Runtime
 * family (ADR-027).
 *
 * Preconditions: built only through the named constructor, at the line
 * that found the fault, with the diagnostics of the exchange: the node, the
 * command's name and the budget, never an argument (errata E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         $client->get('session:42');
 *     } catch (ConnectionResetException $e) {
 *         $e->diagnostics->systemError; // 'Send of 14 bytes failed with errno=32 Broken pipe'
 *     }
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class ConnectionResetException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ConnectionReset, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function whileExchanging(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The connection was reset or broken during the exchange; the connection is discarded.');
    }
}
