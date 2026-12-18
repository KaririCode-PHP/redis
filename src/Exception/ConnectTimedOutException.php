<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\DeadlineExceededException as DeadlineFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4622: the name lookup, the TCP connection and the TLS handshake did
 * not finish within the connect budget (SPEC-001 §6.3). Nothing was
 * sent.
 *
 * A time budget ran out: the DeadlineExceeded family (ADR-027), a kind
 * of Runtime.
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
 *     } catch (ConnectTimedOutException $e) {
 *         $e->diagnostics->limitMs; // 1000, the connect budget
 *     }
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class ConnectTimedOutException extends DeadlineFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ConnectTimedOut, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function withinBudget(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The connection was not established within the connect budget; nothing was sent.');
    }
}
