<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Redis\Exception\InvalidOptionException;

/**
 * The three time budgets of a call (ADR-009): `connectMs` for DNS, TCP and
 * TLS, `readMs` for each reply, and `operationMs` for the whole call,
 * connections, handshake and retries included. Every wait is measured on the
 * monotonic clock against an absolute deadline, so a retry never extends
 * the operation.
 *
 * Preconditions: each budget is between 1 ms and 24 hours. A blocking
 * command adds its own block time to the read budget of its reply.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\Timeouts;
 * use KaririCode\Redis\Exception\InvalidOptionException;
 *
 * $timeouts = new Timeouts(connectMs: 250, readMs: 500, operationMs: 1000);
 * assert($timeouts->connectMs === 250 && $timeouts->readMs === 500);
 * try {
 *     new Timeouts(readMs: -1);
 *     assert(false);
 * } catch (InvalidOptionException) {
 *     // Negative time budgets are not silently accepted.
 * }
 * ```
 *
 * References: ADR-009; SPEC-001 §6.3, §10.1.
 *
 * @api
 */
final readonly class Timeouts
{
    private const int MAXIMUM_MS = 86_400_000;

    /** @throws InvalidOptionException when a budget is outside 1 ms to 24 hours */
    public function __construct(
        public int $connectMs = 1_000,
        public int $readMs = 2_000,
        public int $operationMs = 5_000,
    ) {
        if (!self::fits($connectMs)) {
            throw InvalidOptionException::budgetOutOfRange('connectMs');
        }

        if (!self::fits($readMs)) {
            throw InvalidOptionException::budgetOutOfRange('readMs');
        }

        if (!self::fits($operationMs)) {
            throw InvalidOptionException::budgetOutOfRange('operationMs');
        }
    }

    private static function fits(int $milliseconds): bool
    {
        return $milliseconds >= 1 && $milliseconds <= self::MAXIMUM_MS;
    }
}
