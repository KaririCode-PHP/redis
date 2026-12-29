<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Catalog;

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\ReplicaReads;
use KaririCode\Redis\Enum\CommandFlag;
use KaririCode\Redis\Enum\KeyFlag;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\Command;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which commands a replica may answer (ADR-013), checked over the whole
 * catalog of both families: whatever the table gains, a command that
 * writes, waits or is unknown never passes.
 */
#[CoversClass(ReplicaReads::class)]
final class ReplicaReadsTest extends TestCase
{
    #[Test]
    public function takesTheReadsOfEveryKindOfValueAndTheReadOnlyScripts(): void
    {
        $reads = [
            Command::of('GET', 'k'), Command::of('get', 'k'), Command::of('MGET', 'k', 'l'), Command::of('EXISTS', 'k'), Command::of('TTL', 'k'), Command::of('HGETALL', 'h'),
            Command::of('LRANGE', 'l', 0, -1), Command::of('SMEMBERS', 's'), Command::of('ZRANGE', 'z', 0, -1), Command::of('XRANGE', 'x', '-', '+'),
            Command::of('SORT_RO', 'l'), Command::of('BITFIELD_RO', 'k', 'GET', 'u8', 0), Command::of('DBSIZE'), Command::of('MEMORY', 'USAGE', 'k'),
            Command::of('OBJECT', 'encoding', 'k'), Command::of('EVAL_RO', 'return 1', 0), Command::of('EVALSHA_RO', str_repeat('a', 40), 1, 'k'), Command::of('FCALL_RO', 'f', 0),
        ];

        foreach ($reads as $read) {
            self::assertTrue(new ReplicaReads()->allows($read), implode(' ', array_slice($read->words(), 0, 2)));
        }

        self::assertTrue(new ReplicaReads()->allows(Command::of('DIGEST', 'k')), 'only Redis knows it, as a read');
        self::assertTrue(new ReplicaReads()->allows(Command::of('PHGET', 'k', 'p')), 'only Valkey knows it, as a read');
    }

    /** Each one with the reason that keeps it on the primary. */
    #[Test]
    #[Group('fail-closed')]
    public function leavesEveryOtherCommandToThePrimary(): void
    {
        $commands = [
            'it writes' => [Command::of('SET', 'k', 'v'), Command::of('GETEX', 'k'), Command::of('SORT', 'l'), Command::of('GEORADIUS', 'g', 0, 0, 1, 'km'), Command::of('BITFIELD', 'k')],
            'it may write' => [Command::of('EVAL', 'return 1', 0), Command::of('EVALSHA', str_repeat('a', 40), 0), Command::of('FCALL', 'f', 0), Command::of('PFCOUNT', 'k')],
            'it may wait' => [Command::of('BLPOP', 'l', 1), Command::of('XREAD', 'STREAMS', 'x', '0'), Command::of('WAIT', 1, 1)],
            'it belongs to a transaction' => [Command::of('MULTI'), Command::of('EXEC'), Command::of('WATCH', 'k'), Command::of('UNWATCH'), Command::of('DISCARD')],
            'its cursor belongs to one node' => [Command::of('SCAN', '0'), Command::of('HSCAN', 'h', '0'), Command::of('SSCAN', 's', '0'), Command::of('ZSCAN', 'z', '0'), Command::of('PHSCAN', 'k', 'p', '0')],
            'it is about the node\'s own memory' => [Command::of('TOUCH', 'k'), Command::of('OBJECT', 'IDLETIME', 'k'), Command::of('OBJECT', 'freq', 'k')],
            'it is about the connection or the server' => [Command::of('READONLY'), Command::of('ASKING'), Command::of('PING'), Command::of('INFO'), Command::of('PUBLISH', 'c', 'm')],
            'the catalog does not know it' => [Command::of('JSON.GET', 'k'), Command::of('NOSUCHCOMMAND'), Command::of('OBJECT'), Command::of('OBJECT', 'NOSUCH', 'k')],
        ];

        foreach ($commands as $reason => $refused) {
            foreach ($refused as $command) {
                self::assertFalse(new ReplicaReads()->allows($command), $command->name . ': ' . $reason);
            }
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function takesNoCommandOfTheCatalogThatWritesOrWaits(): void
    {
        $catalog = new CommandCatalog();
        $reads = new ReplicaReads($catalog);
        $allowed = 0;
        foreach (ServerFamily::cases() as $family) {
            foreach ($catalog->names($family) as $name) {
                $spec = $catalog->find($name, $family);
                if ($spec === null || !$reads->allows(Command::of(...explode(' ', $name)))) {
                    continue;
                }

                ++$allowed;
                self::assertTrue($spec->has(CommandFlag::ReadOnly), $name);
                foreach ([CommandFlag::Write, CommandFlag::Blocking, CommandFlag::PubSub, CommandFlag::Admin] as $flag) {
                    self::assertFalse($spec->has($flag), $name . ' is ' . $flag->value);
                }

                foreach ($spec->keySpecs as $keySpec) {
                    self::assertTrue($keySpec->has(KeyFlag::ReadOnly), $name);
                    self::assertFalse($keySpec->has(KeyFlag::ReadWrite) || $keySpec->has(KeyFlag::Overwrite) || $keySpec->has(KeyFlag::Remove), $name);
                }
            }
        }

        self::assertGreaterThan(150, $allowed, 'both families were read');
    }
}
