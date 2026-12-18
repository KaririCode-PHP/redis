<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Execution;

use Closure;
use KaririCode\Contract\Resilience\RetryPolicy;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\ExchangeFailure;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\TryAgainException;
use Throwable;

/**
 * The retries of ADR-012: a call runs again when the server did not run
 * it, or when it may run twice. That is a failure before the command's
 * last byte left the client (a refused or unresolved connect, a connect or
 * TLS handshake that failed, a write cut short); an error reply that passes
 * with time (`LOADING`, `TRYAGAIN`, `CLUSTERDOWN`, `MASTERDOWN`, and
 * `READONLY`, which a router answers by finding the primary again); and a
 * lost reply to a call whose command only reads or that the caller marked
 * `Idempotent::Yes`. Every other error reply is final, and so is anything
 * that is not a failure of an exchange (an invalid option, a malformed
 * reply). The waits are full-jitter exponential back-off: before the next
 * attempt, a random delay up to a ceiling that starts at `$firstDelayMs`
 * and doubles after each attempt, up to `$longestDelayMs`.
 *
 * Preconditions: `$attempt` is the number of calls already made, all of
 * them failed, as kariricode/contract's `RetryPolicy` states; the client
 * reads it from the failure's diagnostics. The client keeps the operation's
 * deadline: a delay that would pass it ends the call instead (ADR-009).
 *
 * Thread-safety: stateless; one instance serves every client.
 *
 * Side effects: none; the client waits.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
 * use KaririCode\Redis\Enum\Execution;
 * use KaririCode\Redis\Enum\Phase;
 * use KaririCode\Redis\Exception\ConnectionRefusedException;
 * use KaririCode\Redis\ValueObject\Diagnostics;
 *
 * $policy = new DefaultRetryPolicy();
 * $refused = ConnectionRefusedException::byNode(new Diagnostics(node: '127.0.0.1:6379', phase: Phase::Connect, execution: Execution::NotSent));
 *
 * assert($policy->shouldRetry($refused, attempt: 1) && !$policy->shouldRetry($refused, attempt: 3));
 * assert($policy->delayMilliseconds($refused, attempt: 2) <= 100);
 * ```
 *
 * References: ADR-009; ADR-010; ADR-012; SPEC-001 §8.5; kariricode/contract
 * `Resilience\RetryPolicy`; Brooker, "Exponential Backoff And Jitter", AWS
 * Architecture Blog (2015).
 *
 * @api
 */
final readonly class DefaultRetryPolicy implements RetryPolicy
{
    private const int MOST_ATTEMPTS = 100;

    private const int LONGEST_MS = 86_400_000;

    /** Past this many doublings every ceiling exceeds LONGEST_MS, so the shift never overflows. */
    private const int MOST_DOUBLINGS = 32;

    /** Error replies of a server that takes the command once a moment has passed. */
    private const array PASSING = [
        ServerLoadingException::class,
        TryAgainException::class,
        ClusterDownException::class,
        MasterDownException::class,
        ReadOnlyReplicaException::class,
    ];

    /** @var Closure(int, int): int */
    private Closure $random;

    /**
     * @param int $attempts the most calls, the first one included: 1 makes no retry
     * @param int $firstDelayMs the ceiling of the delay after the first attempt; each next ceiling doubles
     * @param int $longestDelayMs the most a ceiling grows to
     * @param (Closure(int, int): int)|null $random picks a whole number from its first argument to its second,
     *                                       both included; random_int() unless a test fixes the delays
     *
     * @throws InvalidOptionException when the attempts are outside 1 to 100, or a delay outside 0 to 24 hours or
     *                                the first longer than the longest
     */
    public function __construct(
        public int $attempts = 3,
        public int $firstDelayMs = 50,
        public int $longestDelayMs = 1_000,
        ?Closure $random = null,
    ) {
        if ($attempts < 1 || $attempts > self::MOST_ATTEMPTS) {
            throw InvalidOptionException::attemptsOutOfRange();
        }

        if ($firstDelayMs < 0 || $firstDelayMs > $longestDelayMs || $longestDelayMs > self::LONGEST_MS) {
            throw InvalidOptionException::backOffOutOfRange();
        }

        $this->random = $random ?? random_int(...);
    }

    #[\Override]
    public function shouldRetry(Throwable $error, int $attempt): bool
    {
        if ($attempt >= $this->attempts || !$error instanceof ExchangeFailure) {
            return false;
        }

        return match ($error->diagnostics->execution) {
            Execution::NotSent => true,
            Execution::Rejected => in_array(needle: $error::class, haystack: self::PASSING, strict: true),
            Execution::Unknown => $error->diagnostics->idempotent,
            Execution::Executed => false,
        };
    }

    #[\Override]
    public function delayMilliseconds(Throwable $error, int $attempt): int
    {
        $doublings = min(max($attempt - 1, 0), self::MOST_DOUBLINGS);

        return ($this->random)(0, min($this->longestDelayMs, $this->firstDelayMs << $doublings));
    }
}
