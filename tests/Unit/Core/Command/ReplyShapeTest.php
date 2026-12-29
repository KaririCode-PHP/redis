<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Command;

use KaririCode\Redis\Core\Command\ReplyShape;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\ExpiryOutcome;
use KaririCode\Redis\Enum\PersistOutcome;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Expiration;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;
use KaririCode\Redis\ValueObject\ScoredMember;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** One documented shape per typed method, the same in RESP2 and RESP3 (ADR-015, S32). */
#[CoversClass(ReplyShape::class)]
final class ReplyShapeTest extends TestCase
{
    #[Test]
    public function readsTheShapesOfBothProtocols(): void
    {
        $shape = new ReplyShape('127.0.0.1:6379');
        $command = Command::of('X');

        self::assertSame('abc', $shape->text($command, 'abc'));
        self::assertSame('hello', $shape->text($command, new VerbatimString('txt', 'hello')), 'a verbatim string is its text');
        self::assertNull($shape->nullableText($command, null));
        self::assertSame('', $shape->nullableText($command, ''));
        self::assertSame(['a', null, ''], $shape->nullableTexts($command, ['a', null, '']));
        self::assertSame(['a'], $shape->nullableTexts($command, [3 => 'a']), 'a list');
        self::assertSame(-7, $shape->integer($command, -7));
        self::assertSame([1.5, 1.5, 2.0], [$shape->number($command, 1.5), $shape->number($command, '1.5'), $shape->number($command, '2')]);
        self::assertSame([INF, INF, -INF, -INF, INF], [$shape->number($command, INF), $shape->number($command, 'inf'), $shape->number($command, '-inf'), $shape->number($command, '-INF'), $shape->number($command, '+inf')]);
        self::assertSame([true, false, true, false], [$shape->flag($command, 1), $shape->flag($command, 0), $shape->flag($command, true), $shape->flag($command, false)]);
        self::assertSame([true, false], [$shape->written($command, 'OK'), $shape->written($command, null)]);
        $shape->ok($command, 'OK');
        self::assertSame(['a', 'b'], $shape->texts($command, [3 => 'a', 9 => 'b']), 'a list');
        self::assertSame([3, -1], $shape->integers($command, [4 => 3, 9 => -1]), 'a list');
        self::assertSame([true, false, true], $shape->flags($command, [4 => 1, 7 => 0, 9 => true]), 'a list');
        self::assertSame([1.5, null], $shape->nullableNumbers($command, [3 => '1.5', 8 => null]), 'a list');
        $scored = static fn(ScoredMember ...$members): array => array_map(static fn(ScoredMember $m): array => [$m->member, $m->score], $members);
        self::assertSame([['a', 1.0], ['b', 2.0]], $scored(...$shape->scoredMembers($command, [5 => 'a', 6 => '1', 9 => 'b', 12 => 2.0])), 'a flat list that is not a list');
        self::assertSame([['a', 1.0]], $scored(...$shape->scoredMembers($command, [4 => [7 => 'a', 9 => 1.0]])), 'pairs that are not lists');
        $pop = $shape->sortedSetPop($command, [3 => 'k', 5 => 'm', 8 => '2']);
        self::assertSame(['k', [['m', 2.0]]], [$pop?->key, $scored(...($pop === null ? [] : $pop->members))], 'a pop that is not a list');
        $pop = $shape->sortedSetPop($command, [3 => 'k', 5 => [[0 => 'm', 1 => 1.0]]]);
        self::assertSame(['k', [['m', 1.0]]], [$pop?->key, $scored(...($pop === null ? [] : $pop->members))]);
        self::assertSame([null, 7], [$shape->nullableInteger($command, null), $shape->nullableInteger($command, 7)]);
        self::assertSame([[], ['a']], [$shape->textsOrNone($command, null), $shape->textsOrNone($command, ['a'])]);
        self::assertSame(['17', ['a']], $shape->page($command, ['17', ['a']]));
        $fields = $shape->fields($command, Map::fromPairs(['7', 'seven', 'name', 'ana']));
        self::assertSame([['7', 'name'], ['seven', 'ana']], [$fields->names(), $fields->values()], 'a RESP3 map');
        $fields = $shape->fields($command, ['7', 'seven']);
        self::assertSame([['7'], ['seven']], [$fields->names(), $fields->values()], 'RESP2\'s flat list');
        self::assertCount(0, $shape->fields($command, Map::fromPairs([])));
        self::assertSame([ExpiryOutcome::Set, ExpiryOutcome::Missing], $shape->expiryOutcomes(command: $command, value: [5 => 1, 9 => -2], asked: 2), 'a list');
        self::assertSame([PersistOutcome::NoExpiry], $shape->persistOutcomes(command: $command, value: [3 => -1], asked: 1), 'a list');
        self::assertSame([[true, 7]], array_map(static fn(Expiration $e): array => [$e->exists, $e->value], $shape->expirations(command: $command, value: [4 => 7], asked: 1)), 'a list');
        self::assertSame([ExpiryOutcome::Missing, ExpiryOutcome::Missing], $shape->expiryOutcomes(command: $command, value: [], asked: 2), 'an empty reply: a missing key');
        [$cursor, $page] = $shape->fieldsPage($command, ['0', ['a', '1']]);
        self::assertSame(['0', ['a'], ['1']], [$cursor, $page->names(), $page->values()]);
        self::assertNull($shape->execReplies(exec: $command, value: null, queued: 2), 'a watched key changed: the server ran none');
        self::assertSame(['OK', 7], $shape->execReplies(exec: $command, value: [4 => 'OK', 9 => 7], queued: 2), 'one reply per queued command, as a list');
        self::assertSame([], $shape->execReplies(exec: $command, value: [], queued: 0));
    }

    /** SPEC-001 §7.2: a Sentinel names the primary's host and port, or nothing for a service it does not know. */
    #[Test]
    public function readsTheAddressASentinelNames(): void
    {
        $shape = new ReplyShape('10.0.0.1:26379');
        $question = Command::of('SENTINEL', 'get-master-addr-by-name', 'cache');

        self::assertNull($shape->primaryAddress($question, null));
        self::assertSame('10.0.0.5:6379', $shape->primaryAddress($question, ['10.0.0.5', '6379'])?->label());
        self::assertSame('[::1]:1', $shape->primaryAddress($question, ['::1', '1'])?->label());
        self::assertSame('cache-2.internal:65535', $shape->primaryAddress($question, [4 => 'cache-2.internal', 7 => '65535'])?->label(), 'a host name a Sentinel announces, in a list');
    }

    /** The replicas a Sentinel lists, in either protocol, without those it takes for down: a node that is gone for good stays listed. */
    #[Test]
    public function readsTheReplicasASentinelNames(): void
    {
        $shape = new ReplyShape('10.0.0.1:26379');
        $question = Command::of('SENTINEL', 'replicas', 'cache');
        $replica = static fn(string $host, string $flags): array => ['name', "{$host}:6379", 'ip', $host, 'port', '6379', 'flags', $flags, 'master-link-status', 'err'];
        $listed = [
            $replica('10.0.0.6', 'slave'),
            $replica('10.0.0.7', 's_down,slave'),
            $replica('10.0.0.8', 'o_down,slave'),
            $replica('10.0.0.9', 'slave,disconnected'),
            $replica('10.0.0.10', 'reconf_inprog,slave'),
        ];
        $expected = ['10.0.0.6:6379', '10.0.0.9:6379', '10.0.0.10:6379'];

        foreach ([$listed, array_map(Map::fromPairs(...), $listed)] as $reply) {
            self::assertSame($expected, array_map(static fn(Endpoint $node): string => $node->label(), $shape->replicaAddresses($question, $reply)));
        }
        self::assertSame([], $shape->replicaAddresses($question, []));
    }

    /** @return iterable<string, array{\Closure(ReplyShape, Command, mixed): mixed, mixed}> */
    public static function otherShapes(): iterable
    {
        $text = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->text($command, $value);
        $nullableText = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->nullableText($command, $value);
        $nullableTexts = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->nullableTexts($command, $value);
        $integer = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->integer($command, $value);
        $number = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->number($command, $value);
        $flag = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->flag($command, $value);
        $written = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->written($command, $value);
        $texts = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->texts($command, $value);
        $page = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->page($command, $value);
        $fields = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->fields($command, $value);
        $fieldsPage = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->fieldsPage($command, $value);
        $integers = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->integers($command, $value);
        $flags = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->flags($command, $value);
        $nullableInteger = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->nullableInteger($command, $value);
        $execReplies = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->execReplies(exec: $command, value: $value, queued: 2);
        $address = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->primaryAddress($command, $value);
        $replicas = static fn(ReplyShape $shape, Command $command, mixed $value): mixed => $shape->replicaAddresses($command, $value);
        $ok = static function (ReplyShape $shape, Command $command, mixed $value): mixed {
            $shape->ok($command, $value);

            return null;
        };

        yield 'text: an integer' => [$text, 7];
        yield 'text: null' => [$text, null];
        yield 'nullable text: a list' => [$nullableText, ['a']];
        yield 'nullable texts: a string' => [$nullableTexts, 'a'];
        yield 'nullable texts: an integer inside' => [$nullableTexts, ['a', 7]];
        yield 'integer: a string' => [$integer, '7'];
        yield 'integer: a float' => [$integer, 7.0];
        yield 'number: a word' => [$number, 'seven'];
        yield 'number: an integer, which neither protocol sends for a double' => [$number, 3];
        yield 'number: null' => [$number, null];
        yield 'number: a map' => [$number, Map::fromPairs([])];
        yield 'flag: 2' => [$flag, 2];
        yield 'flag: a string' => [$flag, '1'];
        yield 'written: another string' => [$written, 'QUEUED'];
        yield 'written: true' => [$written, true];
        yield 'ok: null' => [$ok, null];
        yield 'ok: another string' => [$ok, 'QUEUED'];
        yield 'texts: a string' => [$texts, 'a'];
        yield 'texts: null inside' => [$texts, ['a', null]];
        yield 'page: three elements' => [$page, ['0', ['a'], 'x']];
        yield 'page: the cursor alone' => [$page, ['0']];
        yield 'page: a string' => [$page, '0'];
        yield 'page: an integer cursor' => [$page, [0, ['a']]];
        yield 'fields: a name without its value' => [$fields, ['a', '1', 'b']];
        yield 'fields: an integer value in a map' => [$fields, Map::fromPairs(['a', 1])];
        yield 'fields: a string' => [$fields, 'a'];
        yield 'fields page: a name without its value' => [$fieldsPage, ['0', ['a']]];
        yield 'integers: a string inside' => [$integers, [1, '2']];
        yield 'flags: 2 inside' => [$flags, [1, 2]];
        yield 'flags: an integer' => [$flags, 1];
        yield 'integers: an integer' => [$integers, 1];
        yield 'nullable integer: a string' => [$nullableInteger, '1'];
        yield 'primary address: a host alone' => [$address, ['10.0.0.5']];
        yield 'primary address: three elements' => [$address, ['10.0.0.5', '6379', 'x']];
        yield 'primary address: an integer port' => [$address, ['10.0.0.5', 6379]];
        yield 'primary address: port 0' => [$address, ['10.0.0.5', '0']];
        yield 'primary address: port 65536' => [$address, ['10.0.0.5', '65536']];
        yield 'primary address: a port with a leading zero' => [$address, ['10.0.0.5', '06379']];
        yield 'primary address: a port with a sign' => [$address, ['10.0.0.5', '+6379']];
        yield 'primary address: a port of six digits' => [$address, ['10.0.0.5', '163790']];
        yield 'primary address: a port with a space' => [$address, ['10.0.0.5', '6379 ']];
        yield 'primary address: a host with a space' => [$address, ['10.0.0 5', '6379']];
        yield 'primary address: a string' => [$address, '10.0.0.5:6379'];
        yield 'replicas: null' => [$replicas, null];
        yield 'replicas: a string inside' => [$replicas, ['10.0.0.5:6379']];
        yield 'replicas: one without its flags' => [$replicas, [['ip', '10.0.0.5', 'port', '6379']]];
        yield 'replicas: one without its host' => [$replicas, [['port', '6379', 'flags', 'slave']]];
        yield 'replicas: one without its port' => [$replicas, [['ip', '10.0.0.5', 'flags', 'slave']]];
        yield 'replicas: one with a host that is none' => [$replicas, [['ip', '', 'port', '6379', 'flags', 'slave']]];
        yield 'EXEC replies: one reply fewer than the commands queued' => [$execReplies, ['OK']];
        yield 'EXEC replies: one reply more than the commands queued' => [$execReplies, ['OK', 1, 2]];
        yield 'EXEC replies: a string' => [$execReplies, 'OK'];
    }

    /** @param \Closure(ReplyShape, Command, mixed): mixed $read */
    #[Test]
    #[DataProvider('otherShapes')]
    public function reportsAnotherShapeAsAnUnexpectedReply(\Closure $read, mixed $value): void
    {
        try {
            $read(new ReplyShape('10.0.0.7:6380'), Command::of('GET', 'k'), $value);
            self::fail('the shape was accepted');
        } catch (UnexpectedReplyException $e) {
            self::assertSame('[RD_4652] The reply has another shape than the command documents, which the typed method cannot read.', $e->getMessage());
            self::assertSame(['10.0.0.7:6380', Phase::Read, Execution::Executed, 'GET'], [$e->diagnostics->node, $e->diagnostics->phase, $e->diagnostics->execution, $e->diagnostics->command]);
        }
    }
}
