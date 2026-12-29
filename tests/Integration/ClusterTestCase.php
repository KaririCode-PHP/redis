<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Integration;

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Configuration\ClusterSeeds;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Tests\Support\ClusterNodes;
use KaririCode\Redis\Tests\Support\NodeTraffic;
use KaririCode\Redis\ValueObject\Endpoint;

/**
 * A client of a real cluster per family and the cluster's own word, for the
 * suites of SPEC-001 §7.3: tools/cluster/group.sh starts three primaries
 * and a replica of each.
 */
abstract class ClusterTestCase extends ServerTestCase
{
    /** Hash tags whose slots the script gives to the first, the second and the third primary: 3300, 7365 and 15495. */
    private const array TAGS = ['{b}', '{c}', '{a}'];

    /** @return iterable<string, array{ServerFamily}> */
    final public static function families(): iterable
    {
        yield 'Redis' => [ServerFamily::Redis];
        yield 'Valkey' => [ServerFamily::Valkey];
    }

    /** The nodes of a family's cluster, or a skipped test when the family has none. */
    final protected static function cluster(ServerFamily $family): ClusterNodes
    {
        $seeds = ClientConfig::fromDsn(self::clusterDsn($family))->endpoint;
        self::assertInstanceOf(ClusterSeeds::class, $seeds);

        return new ClusterNodes(array_map(static fn(Endpoint $seed): string => $seed->label(), $seeds->seeds));
    }

    /** A client of a family's cluster, $options added to its DSN, whose commands $traffic keeps when there is one. */
    final protected static function client(ServerFamily $family, string $options = '', ?NodeTraffic $traffic = null): Client
    {
        return new Client(ClientConfig::fromDsn(self::clusterDsn($family) . $options), $traffic === null ? null : $traffic->transport(...));
    }

    /** @return array{string, string, string} keys of one test, one on each primary while no slot has moved */
    final protected static function keys(): array
    {
        $name = 'kariricode-' . bin2hex(random_bytes(4)) . '-';

        return [$name . self::TAGS[0], $name . self::TAGS[1], $name . self::TAGS[2]];
    }
}
