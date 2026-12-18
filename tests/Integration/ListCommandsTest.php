<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Command\Block;
use KaririCode\Redis\Command\ListMove;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Command\ListMethods;
use KaririCode\Redis\Enum\ListEnd;
use KaririCode\Redis\Enum\Placement;
use KaririCode\Redis\Enum\Protocol;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\ListPop;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The list commands against the real servers, in RESP3 and RESP2
 * (ADR-026): every call reads the same PHP value in both, a blocking pop
 * that waits in vain ends with null, and under a key prefix a pop names
 * the key without it (ADR-015).
 */
#[CoversClass(Client::class)]
#[CoversTrait(ListMethods::class)]
final class ListCommandsTest extends ServerTestCase
{
    private const array EXPECTED = [
        'RPUSH' => 3,
        'LPUSH' => 4,
        'LPUSHX and RPUSHX of a missing list' => [0, 0],
        'RPUSHX' => 5,
        'LRANGE' => ['z', 'a', 'b', 'c', 'a'],
        'LLEN' => 5,
        'LINDEX' => ['z', 'a', null],
        'LINSERT' => [6, null, 0],
        'LPOS' => [2, 5, null, [2, 5]],
        'LREM' => 1,
        'LSET and LTRIM' => ['A', 'y', 'a', 'b'],
        'LPOP and RPOP' => ['A', 'b', null],
        'LPOP and RPOP with a count' => [['y'], ['a'], []],
        'LMOVE' => ['m', ['m'], null],
        'LMPOP' => ['lmpop:b', ['3', '2']],
        'LMPOP of nothing' => null,
        'BLPOP and BRPOP' => [['blpop:b', ['x']], ['blpop:b', ['y']]],
        'BLPOP, the wait ended' => null,
        'BLMOVE' => ['m', null],
        'BLMPOP' => ['lmpop:b', ['1']],
        'BLMPOP without end, an element there' => ['lmpop:a', ['0']],
    ];

    #[Test]
    #[TestWith([ServerFamily::Redis])]
    #[TestWith([ServerFamily::Valkey])]
    public function readsTheSameValuesInBothProtocols(ServerFamily $family): void
    {
        foreach ([Protocol::Resp3, Protocol::Resp2] as $protocol) {
            $prefix = 'kariricode:lists:' . bin2hex(random_bytes(4)) . ':';
            $client = new Client(new ClientConfig(endpoint: self::endpoint($family), protocol: $protocol, prefix: $prefix));

            self::assertSame(self::EXPECTED, self::calls($client), $protocol->name);
            $client->del('l', 'm', 'n', 'lmpop:a', 'lmpop:b', 'blpop:b');
            $client->close();
        }
    }

    /** @return array<string, mixed> */
    private static function calls(Client $client): array
    {
        $pop = static fn(?ListPop $pop): mixed => $pop === null ? null : [$pop->key, $pop->elements];
        $wait = Block::seconds(0.05);
        $calls = [
            'RPUSH' => $client->rpush('l', 'a', 'b', 'c'),
            'LPUSH' => $client->lpush('l', 'z'),
            'LPUSHX and RPUSHX of a missing list' => [$client->lpushX('missing', 'a'), $client->rpushX('missing', 'a')],
            'RPUSHX' => $client->rpushX('l', 'a'),
            'LRANGE' => $client->lrange('l', 0, -1),
            'LLEN' => $client->llen('l'),
            'LINDEX' => [$client->lindex('l', 0), $client->lindex('l', -1), $client->lindex('l', 99)],
            'LINSERT' => [$client->linsert('l', Placement::After, 'z', 'y'), $client->linsert('l', Placement::Before, 'q', 'x'), $client->linsert('missing', Placement::Before, 'q', 'x')],
            'LPOS' => [$client->lpos('l', 'a'), $client->lpos('l', 'a', -1), $client->lpos('l', 'q'), $client->lposAll('l', 'a')],
            'LREM' => $client->lrem('l', 'a', 1, ListEnd::Right),
        ];
        $client->lset('l', 0, 'A');
        $client->ltrim('l', 0, 3);
        $calls['LSET and LTRIM'] = $client->lrange('l', 0, -1);
        $calls['LPOP and RPOP'] = [$client->lpop('l'), $client->rpop('l'), $client->lpop('missing')];
        $calls['LPOP and RPOP with a count'] = [$client->lpopCount('l', 1), $client->rpopCount('l', 5), $client->lpopCount('missing', 2)];
        $client->rpush('m', 'm');
        $calls['LMOVE'] = [$client->lmove('m', 'n', ListMove::of(ListEnd::Left, ListEnd::Right)), $client->lrange('n', 0, -1), $client->lmove('m', 'n', ListMove::of(ListEnd::Left, ListEnd::Right))];
        $client->rpush('lmpop:b', '1', '2', '3');
        $calls['LMPOP'] = $pop($client->lmpop(['lmpop:a', 'lmpop:b'], ListEnd::Right, 2));
        $calls['LMPOP of nothing'] = $pop($client->lmpop(['lmpop:a'], ListEnd::Left));
        $client->rpush('blpop:b', 'x', 'y');
        $calls['BLPOP and BRPOP'] = [$pop($client->blpop($wait, 'blpop:a', 'blpop:b')), $pop($client->brpop($wait, 'blpop:a', 'blpop:b'))];
        $calls['BLPOP, the wait ended'] = $pop($client->blpop($wait, 'blpop:a'));
        $calls['BLMOVE'] = [$client->blmove('n', 'm', ListMove::of(ListEnd::Right, ListEnd::Left), $wait), $client->blmove('n', 'm', ListMove::of(ListEnd::Right, ListEnd::Left), $wait)];
        $client->rpush('lmpop:a', '0');
        $calls['BLMPOP'] = $pop($client->blmpop($wait, ['lmpop:b'], ListEnd::Left, 5));
        $calls['BLMPOP without end, an element there'] = $pop($client->blmpop(Block::forever(), ['lmpop:a', 'lmpop:b'], ListEnd::Left));

        return $calls;
    }
}
