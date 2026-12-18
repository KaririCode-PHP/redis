<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\DeadlineExceededException as DeadlineFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4625: no complete reply arrived within the read budget of the
 * command it answers (SPEC-001 §6.3). The server may still be working on
 * the command and may answer later, so the connection is poisoned and
 * closed, never read again (ADR-008): a late reply can never be taken
 * for the next command's.
 *
 * A time budget ran out: the DeadlineExceeded family (ADR-027). The
 * command may have run (`Execution::Unknown`).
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
 *     } catch (ReadTimedOutException $e) {
 *         $e->diagnostics->bytesRead; // the part of the reply that arrived
 *     }
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class ReadTimedOutException extends DeadlineFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::ReadTimedOut, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function withinBudget(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'No complete reply arrived within the read budget; the connection is discarded.');
    }
}
