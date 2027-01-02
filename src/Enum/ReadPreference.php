<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * Which nodes answer the commands that only read (ADR-013), for a client
 * of a cluster or of a Sentinel service:
 *
 * - `Primary`, the default: the primary, whose replies hold every write it
 *   acknowledged;
 * - `PreferReplica`: a replica, or the primary when none is available;
 * - `Replica`: a replica, or the failure RD_4705 when none is available;
 * - `PreferSameZone`: a replica in the client's zone, else the primary when
 *   it is there, else a replica of another zone, else the primary;
 * - `SameZoneOnly`: a replica in the client's zone, or the primary when it
 *   is there, or RD_4705: a read never crosses zones.
 *
 * A replica copies its primary after the write was acknowledged, so a read
 * from one can miss the latest writes, the caller's own included. Whatever
 * the preference, a command that writes, blocks or belongs to a
 * transaction goes to the primary, and so does one the catalog does not
 * know as read-only.
 *
 * Preconditions: none; the cases are constants. `Replica` and
 * `SameZoneOnly` need a cluster or a Sentinel service, and the zones need
 * the client's (`ClientConfig`).
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ClientConfig;
 * use KaririCode\Redis\Enum\ReadPreference;
 *
 * $config = ClientConfig::fromDsn('redis+cluster://10.0.0.1:7000?read_preference=prefer_same_zone&zone=sa-east-1a');
 * assert($config->readPreference === ReadPreference::PreferSameZone && $config->zone === 'sa-east-1a');
 * assert($config->withReadPreference(ReadPreference::Primary)->readPreference === ReadPreference::Primary);
 * ```
 *
 * References: ADR-013; SPEC-001 §7.2, §7.3, §10.1, §10.3.
 *
 * @api
 */
enum ReadPreference
{
    case Primary;
    case PreferReplica;
    case Replica;
    case PreferSameZone;
    case SameZoneOnly;
}
