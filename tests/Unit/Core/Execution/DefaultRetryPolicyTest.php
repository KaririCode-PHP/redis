<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Execution;

use KaririCode\Redis\Core\Execution\DefaultRetryPolicy;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\ClosedByPeerException;
use KaririCode\Redis\Exception\ClusterDownException;
use KaririCode\Redis\Exception\CommandRejectedException;
use KaririCode\Redis\Exception\ConnectionRefusedException;
use KaririCode\Redis\Exception\ConnectionResetException;
use KaririCode\Redis\Exception\ConnectTimedOutException;
use KaririCode\Redis\Exception\HostUnresolvedException;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\MalformedFrameException;
use KaririCode\Redis\Exception\MasterDownException;
use KaririCode\Redis\Exception\MaxClientsReachedException;
use KaririCode\Redis\Exception\NoPermissionException;
use KaririCode\Redis\Exception\NotAuthenticatedException;
use KaririCode\Redis\Exception\ReadOnlyReplicaException;
use KaririCode\Redis\Exception\ReadTimedOutException;
use KaririCode\Redis\Exception\ScriptBusyException;
use KaririCode\Redis\Exception\ServerErrorException;
use KaririCode\Redis\Exception\ServerLoadingException;
use KaririCode\Redis\Exception\ServerOutOfMemoryException;
use KaririCode\Redis\Exception\TlsHandshakeFailedException;
use KaririCode\Redis\Exception\TryAgainException;
use KaririCode\Redis\Exception\WriteTimedOutException;
use KaririCode\Redis\Exception\WrongCredentialsException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\ValueObject\Diagnostics;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The retries of ADR-012 and SPEC-001 §8.5: what the server did not run,
 * and what may run twice, runs again, after a full-jitter back-off.
 */
#[CoversClass(DefaultRetryPolicy::class)]
final class DefaultRetryPolicyTest extends TestCase
{
    /** @return iterable<string, array{Throwable}> */
    public static function notRun(): iterable
    {
        yield 'connect refused' => [ConnectionRefusedException::byNode(self::diagnostics(Phase::Connect, Execution::NotSent))];
        yield 'host unresolved' => [HostUnresolvedException::byResolver(self::diagnostics(Phase::Connect, Execution::NotSent))];
        yield 'connect timed out' => [ConnectTimedOutException::withinBudget(self::diagnostics(Phase::Connect, Execution::NotSent))];
        yield 'TLS handshake failed' => [TlsHandshakeFailedException::withNode(self::diagnostics(Phase::Connect, Execution::NotSent))];
        yield 'write timed out before the last byte' => [WriteTimedOutException::withinBudget(self::diagnostics(Phase::Write, Execution::NotSent))];
        yield 'reset while writing' => [ConnectionResetException::whileExchanging(self::diagnostics(Phase::Write, Execution::NotSent))];
        yield 'handshake read timed out' => [ReadTimedOutException::withinBudget(self::diagnostics(Phase::Handshake, Execution::NotSent))];
        yield 'LOADING' => [ServerLoadingException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'TRYAGAIN' => [TryAgainException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'CLUSTERDOWN' => [ClusterDownException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'MASTERDOWN' => [MasterDownException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'READONLY, which a router answers by finding the primary' => [ReadOnlyReplicaException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'lost reply to a call that may run twice' => [ClosedByPeerException::whileReplyDue(self::diagnostics(Phase::Read, Execution::Unknown, idempotent: true))];
        yield 'read timed out on a call that may run twice' => [ReadTimedOutException::withinBudget(self::diagnostics(Phase::Read, Execution::Unknown, idempotent: true))];
    }

    #[Test]
    #[DataProvider('notRun')]
    public function retriesWhatTheServerDidNotRunOrWhatMayRunTwice(Throwable $failure): void
    {
        $policy = new DefaultRetryPolicy();

        self::assertTrue($policy->shouldRetry($failure, 1), 'after the first attempt');
        self::assertTrue($policy->shouldRetry($failure, 2), 'after the second');
        self::assertFalse($policy->shouldRetry($failure, 3), 'three attempts at most');
    }

    /** @return iterable<string, array{Throwable}> */
    public static function final(): iterable
    {
        yield 'lost reply to a write' => [ClosedByPeerException::whileReplyDue(self::diagnostics(Phase::Read, Execution::Unknown))];
        yield 'read timed out on a write' => [ReadTimedOutException::withinBudget(self::diagnostics(Phase::Read, Execution::Unknown))];
        yield 'reset after a write left' => [ConnectionResetException::whileExchanging(self::diagnostics(Phase::Read, Execution::Unknown))];
        yield 'a reply that came, even to a read' => [ServerErrorException::byServer(self::diagnostics(Phase::Read, Execution::Executed, idempotent: true))];
        yield 'BUSY' => [ScriptBusyException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'OOM' => [ServerOutOfMemoryException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'NOPERM' => [NoPermissionException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'NOAUTH' => [NotAuthenticatedException::byServer(self::diagnostics(Phase::Handshake, Execution::Rejected))];
        yield 'WRONGPASS' => [WrongCredentialsException::byServer(self::diagnostics(Phase::Handshake, Execution::Rejected))];
        yield 'WRONGTYPE' => [WrongTypeException::byServer(self::diagnostics(Phase::Read, Execution::Rejected, idempotent: true))];
        yield 'a syntax error' => [CommandRejectedException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'max clients' => [MaxClientsReachedException::byServer(self::diagnostics(Phase::Handshake, Execution::Rejected))];
        yield 'an unmapped error' => [ServerErrorException::byServer(self::diagnostics(Phase::Read, Execution::Rejected))];
        yield 'a malformed reply, which carries no diagnostics' => [MalformedFrameException::payloadWithoutCrlf(12)];
        yield 'an invalid option' => [InvalidOptionException::databaseBelowZero()];
        yield 'anything else' => [new \RuntimeException('disk full')];
    }

    #[Test]
    #[DataProvider('final')]
    #[Group('fail-closed')]
    public function neverRetriesWhatMayHaveRunOrWillFailAgain(Throwable $failure): void
    {
        self::assertFalse(new DefaultRetryPolicy()->shouldRetry($failure, 1));
    }

    #[Test]
    public function makesAsManyAttemptsAsConfigured(): void
    {
        $refused = ConnectionRefusedException::byNode(self::diagnostics(Phase::Connect, Execution::NotSent));

        self::assertFalse(new DefaultRetryPolicy(attempts: 1)->shouldRetry($refused, 1), 'one attempt is no retry');
        self::assertTrue(new DefaultRetryPolicy(attempts: 5)->shouldRetry($refused, 4));
        self::assertFalse(new DefaultRetryPolicy(attempts: 5)->shouldRetry($refused, 5));
    }

    #[Test]
    public function doublesTheCeilingOfTheDelayUpToTheLongest(): void
    {
        $asked = [];
        $policy = new DefaultRetryPolicy(random: static function (int $min, int $max) use (&$asked): int {
            $asked[] = [$min, $max];

            return $max;
        });
        $failure = new \RuntimeException('any');

        $ceilings = array_map(static fn(int $attempt): int => $policy->delayMilliseconds($failure, $attempt), [1, 2, 3, 4, 5, 6, 7, 1_000, \PHP_INT_MAX]);

        self::assertSame([50, 100, 200, 400, 800, 1_000, 1_000, 1_000, 1_000], $ceilings);
        self::assertSame([0, 50], $asked[0], 'full jitter: anything from no wait to the ceiling');
        self::assertSame(50, $policy->delayMilliseconds($failure, 0), 'an attempt below 1 reads as the first');
        self::assertSame(1_000, new DefaultRetryPolicy(firstDelayMs: 1, longestDelayMs: 1_000, random: static fn(int $min, int $max): int => $max)->delayMilliseconds($failure, 11));
        self::assertSame(512, new DefaultRetryPolicy(firstDelayMs: 1, longestDelayMs: 1_000, random: static fn(int $min, int $max): int => $max)->delayMilliseconds($failure, 10));
    }

    #[Test]
    public function waitsARandomTimeUpToTheCeiling(): void
    {
        $failure = new \RuntimeException('any');
        $policy = new DefaultRetryPolicy();

        $delays = array_map(static fn(): int => $policy->delayMilliseconds($failure, 2), range(1, 400));

        self::assertGreaterThanOrEqual(0, min($delays));
        self::assertLessThanOrEqual(100, max($delays));
        self::assertGreaterThan(10, count(array_unique($delays)), 'random_int by default');
        self::assertSame(0, new DefaultRetryPolicy(firstDelayMs: 0, longestDelayMs: 0)->delayMilliseconds($failure, 3), 'no back-off');
    }

    /** @return iterable<string, array{int, int, int, string}> */
    public static function refusedOptions(): iterable
    {
        yield 'no attempt' => [0, 50, 1_000, 'from 1 to 100 attempts'];
        yield 'more than 100 attempts' => [101, 50, 1_000, 'from 1 to 100 attempts'];
        yield 'a negative delay' => [3, -1, 1_000, 'from 0 to 86400000'];
        yield 'a first delay longer than the longest' => [3, 1_001, 1_000, 'not longer than the longest'];
        yield 'a longest delay over a day' => [3, 50, 86_400_001, 'from 0 to 86400000'];
    }

    #[Test]
    #[DataProvider('refusedOptions')]
    public function refusesAttemptsAndDelaysOutOfRange(int $attempts, int $firstDelayMs, int $longestDelayMs, string $rule): void
    {
        try {
            new DefaultRetryPolicy(attempts: $attempts, firstDelayMs: $firstDelayMs, longestDelayMs: $longestDelayMs);
            self::fail('accepted');
        } catch (InvalidOptionException $e) {
            self::assertStringContainsString($rule, $e->getMessage());
        }
    }

    #[Test]
    public function acceptsTheBoundsOfEachOption(): void
    {
        $lowest = new DefaultRetryPolicy(attempts: 1, firstDelayMs: 0, longestDelayMs: 0);
        $highest = new DefaultRetryPolicy(attempts: 100, firstDelayMs: 86_400_000, longestDelayMs: 86_400_000);

        self::assertSame([1, 0, 0], [$lowest->attempts, $lowest->firstDelayMs, $lowest->longestDelayMs]);
        self::assertSame([100, 86_400_000, 86_400_000], [$highest->attempts, $highest->firstDelayMs, $highest->longestDelayMs]);
    }

    private static function diagnostics(Phase $phase, Execution $execution, bool $idempotent = false): Diagnostics
    {
        return new Diagnostics(node: '127.0.0.1:6379', phase: $phase, execution: $execution, idempotent: $idempotent);
    }
}
