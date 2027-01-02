<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4707: an interrupted multi-part cluster exchange has an unknown aggregate
 * execution outcome. A node's refusal does not prove that a sibling did not
 * execute a command already dispatched to it.
 *
 * Preconditions: at least one part was dispatched before a failure whose
 * local diagnostic otherwise allows a retry.
 * Thread-safety: created per failure.
 * Side effects: none.
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\Exception\ConnectionRefusedException;
 * use KaririCode\Redis\Exception\PartialClusterExchangeException;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * $nodeFailure = ConnectionRefusedException::byNode(new Diagnostics(
 *     node: '127.0.0.1:6380', phase: Phase::Connect, execution: Execution::NotSent,
 * ));
 * $aggregate = PartialClusterExchangeException::afterDispatch($nodeFailure);
 * assert($aggregate->diagnostics->execution === Execution::Unknown);
 * assert($aggregate->getPrevious() === $nodeFailure);
 * ```
 *
 * References: ADR-011, ADR-012; SPEC-001 §8.2, §8.5, §9.1.
 *
 * @api
 */
final class PartialClusterExchangeException extends RuntimeFailure implements ExchangeFailure
{
    /** Aggregate outcome, retaining the failed node's measured context. */
    public readonly Diagnostics $diagnostics;

    private function __construct(ExchangeFailure $cause)
    {
        parent::__construct(
            errorCode: RedisCode::PartialClusterExchange,
            message: 'A part of the cluster operation was already dispatched; its aggregate execution outcome is unknown.',
            previous: $cause,
        );
        $source = $cause->diagnostics;
        $this->diagnostics = new Diagnostics(
            node: $source->node,
            phase: $source->phase,
            execution: Execution::Unknown,
            idempotent: $source->idempotent,
            elapsedMs: $source->elapsedMs,
            limitMs: $source->limitMs,
            command: $source->command,
            bytesWritten: $source->bytesWritten,
            bytesRead: $source->bytesRead,
            attempt: $source->attempt,
            redirects: $source->redirects,
            serverError: $source->serverError,
            systemError: $source->systemError,
        );
    }

    public static function afterDispatch(ExchangeFailure $cause): self
    {
        return new self($cause);
    }
}
