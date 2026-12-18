<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Execution\Script;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\TransactionDiscardedException;
use KaririCode\Redis\Exception\WrongTypeException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Pipelines, transactions and scripts against the real servers, in RESP3
 * and RESP2, under a key prefix (SPEC-001 §8.2, §8.3, §8.6).
 */
#[CoversClass(Client::class)]
final class BatchesTest extends ServerTestCase
{
    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function pipelinesKeepEachReplyAtItsPosition(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $client = self::prefixed($family, $protocol);

            $result = $client->pipeline(Command::of('SET', 'a', '1'), Command::of('INCR', 'a'), Command::of('LPOP', 'a'), Command::of('GET', 'missing'));

            self::assertSame(['OK', 2], array_slice($result->values(), 0, 2), $protocol->name);
            self::assertInstanceOf(ErrorReply::class, $result->values()[2]);
            self::assertNull($result->values()[3]);
            try {
                $result->throwFirstError();
                self::fail('the refusal was not thrown');
            } catch (WrongTypeException $e) {
                self::assertSame('LPOP', $e->diagnostics->command);
            }

            $client->rpush('jobs', 'x');
            self::assertSame([1, ['jobs', 'x'], null], $client->blockingPipeline(null, Command::of('LLEN', 'jobs'), Command::of('BLPOP', 'jobs', 1), Command::of('BLPOP', 'jobs', 0.05))->values());
            $client->rpush('jobs', 'y');
            self::assertSame([['jobs', 'y']], $client->blockingPipeline(Deadline::none(), Command::of('BLPOP', 'jobs', 0))->values());
            $client->del('a', 'jobs');
            $client->close();
        }
    }

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function transactionsCommitAbortAndDiscard(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $prefix = 'kariricode:batches:' . bin2hex(random_bytes(4)) . ':';
            $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol, prefix: $prefix));
            $other = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol, prefix: $prefix));

            $committed = $client->transaction(static fn(): array => [Command::of('SET', 'balance', '10'), Command::of('INCRBY', 'balance', 5), Command::of('LPOP', 'balance')]);
            self::assertTrue($committed->isCommitted(), $protocol->name);
            self::assertSame(['OK', 15], array_slice($committed->replies()->values(), 0, 2));
            self::assertTrue($committed->replies()->isError(2), 'the others ran, as Redis defines');

            $aborted = $client->transaction(static function () use ($client, $other): array {
                $balance = (int) $client->get('balance');
                $other->set('balance', '0');

                return [Command::of('SET', 'balance', $balance - 10)];
            }, watch: ['balance']);
            self::assertTrue($aborted->isAborted());
            self::assertSame('0', $client->get('balance'), 'nothing ran');

            $retried = $client->transaction(static fn(): array => [Command::of('SET', 'balance', (int) $client->get('balance') + 7)], watch: ['balance']);
            self::assertSame([['OK'], '7'], [$retried->replies()->values(), $client->get('balance')]);

            try {
                $client->transaction(static fn(): array => [Command::of('INCR', 'balance'), Command::of('SET', 'balance')]);
                self::fail('the discarded transaction was not thrown');
            } catch (TransactionDiscardedException $e) {
                self::assertSame('SET', $e->diagnostics->command);
            }

            self::assertSame('7', $client->get('balance'), 'a discarded transaction runs nothing');
            $client->del('balance');
            $client->close();
            $other->close();
        }
    }

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function scriptsRunByDigestAfterTheServerLearnsThem(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $client = self::prefixed($family, $protocol);
            $release = Script::of("if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end return 0");
            $client->execute(Command::of('SCRIPT', 'FLUSH'));
            $client->set('lock', 'mine');

            self::assertSame(0, $client->runScript($release, keys: ['lock'], arguments: ['theirs']), 'EVAL after NOSCRIPT');
            self::assertSame(1, $client->runScript($release, keys: ['lock'], arguments: ['mine']), 'EVALSHA');
            self::assertNull($client->get('lock'));
            self::assertSame([1], $client->execute(Command::of('SCRIPT', 'EXISTS', $release->sha1)));
            $echo = Script::readsOnly('return ARGV[1]');
            self::assertSame(['x', 'x'], [$client->runScript($echo, arguments: ['x']), $client->runScript($echo, arguments: ['x'])], 'EVAL_RO, then EVALSHA_RO');
            $client->close();
        }
    }

    private static function prefixed(ServerFamily $family, Protocol $protocol): Client
    {
        return new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol, prefix: 'kariricode:batches:' . bin2hex(random_bytes(4)) . ':'));
    }
}
