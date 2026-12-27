<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

/**
 * What a transaction did (SPEC-001 §8.3, ADR-014): committed, with one
 * reply per queued command, a refused one as a `Reply\ErrorReply` while
 * the others ran, as Redis defines; or aborted, when a watched key changed
 * before `EXEC`, or the connection that held the `WATCH` closed first, and
 * the server ran none. An aborted transaction is the expected outcome of
 * optimistic locking: build it again.
 *
 * Preconditions: built by the client.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\TransactionResult;
 * use KaririCode\Redis\ValueObject\PipelineResult;
 *
 * $aborted = TransactionResult::aborted();
 * assert($aborted->isAborted() && count($aborted->replies()) === 0);
 * $committed = TransactionResult::committed(PipelineResult::empty());
 * assert($committed->isCommitted() && !$committed->isAborted());
 * ```
 *
 * References: redis.io "Transactions"; ADR-007; ADR-014; SPEC-001 §8.3.
 *
 * @api
 */
final readonly class TransactionResult
{
    private function __construct(
        private bool $committed,
        private PipelineResult $replies,
    ) {}

    public static function committed(PipelineResult $replies): self
    {
        return new self(committed: true, replies: $replies);
    }

    public static function aborted(): self
    {
        return new self(committed: false, replies: PipelineResult::empty());
    }

    public function isCommitted(): bool
    {
        return $this->committed;
    }

    public function isAborted(): bool
    {
        return !$this->committed;
    }

    /** The replies of the queued commands, as a pipeline's; none when aborted. */
    public function replies(): PipelineResult
    {
        return $this->replies;
    }
}
