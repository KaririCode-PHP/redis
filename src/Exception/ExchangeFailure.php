<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * Lets a retry policy, a log or a test read what the client knew of a
 * failed exchange with a node, whatever the cause: connecting, shaking
 * hands, writing, reading, or the node's error reply. Every failure of a
 * connection (RD_4620 to RD_4629) and every exception of an error reply
 * implements it; failures of the configuration and of the protocol do not,
 * since they name an option, an offset or a limit instead (SPEC-001 §9).
 *
 * Preconditions: none.
 *
 * Thread-safety: implementations are exceptions, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         $client->execute(Command::of('INCR', 'hits'));
 *     } catch (ExchangeFailure $e) {
 *         $e->diagnostics->execution; // Execution::Unknown: the increment may have run
 *     }
 *
 * References: ADR-007; ADR-012; SPEC-001 §8.5, §9.3.
 *
 * @api
 */
interface ExchangeFailure extends RedisException
{
    public Diagnostics $diagnostics { get; }
}
