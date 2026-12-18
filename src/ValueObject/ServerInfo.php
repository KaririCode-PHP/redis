<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\Reply\Map;

/**
 * What a server said about itself in its `HELLO` reply (ADR-004): its name,
 * which tells Redis from Valkey, its version, the protocol the connection
 * speaks, its mode and role, the connection's ID and, on Valkey 8.1 and
 * later, its availability zone. After the RESP2 fallback only the protocol
 * is known, and the rest reads as empty.
 *
 * Preconditions: none; a field the reply lacks, or sends in another type,
 * reads as empty or 0, so a proxy that trims the reply does not fail the
 * handshake.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\ServerFamily;
 * use KaririCode\Redis\ValueObject\Reply\Map;
 * use KaririCode\Redis\ValueObject\ServerInfo;
 *
 * $info = ServerInfo::fromHello(Map::fromPairs(['server', 'valkey', 'version', '9.2.2', 'proto', 3, 'mode', 'standalone', 'role', 'master']));
 * assert($info->family() === ServerFamily::Valkey && $info->protocol === 3 && $info->role === 'master');
 * ```
 *
 * References: redis.io "HELLO"; ADR-004; SPEC-001 §4.5.
 *
 * @api
 */
final readonly class ServerInfo
{
    public function __construct(
        public int $protocol,
        public string $name = '',
        public string $version = '',
        public string $mode = '',
        public string $role = '',
        public int $clientId = 0,
        public string $availabilityZone = '',
    ) {}

    /** The fields of a `HELLO` reply. */
    public static function fromHello(Map $hello): self
    {
        return new self(
            protocol: self::number($hello->get('proto')),
            name: self::text($hello->get('server')),
            version: self::text($hello->get('version')),
            mode: self::text($hello->get('mode')),
            role: self::text($hello->get('role')),
            clientId: self::number($hello->get('id')),
            availabilityZone: self::text($hello->get('availability_zone')),
        );
    }

    /** Redis or Valkey, by the server's name; Redis when it said none. */
    public function family(): ServerFamily
    {
        return ServerFamily::fromHello($this->name);
    }

    private static function text(mixed $field): string
    {
        return is_string($field) ? $field : '';
    }

    private static function number(mixed $field): int
    {
        return is_int($field) ? $field : 0;
    }
}
