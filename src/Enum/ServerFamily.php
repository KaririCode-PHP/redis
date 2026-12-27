<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * The server implementation a connection talks to, as its `HELLO` reply
 * names it in the `server` field; the catalog keeps one table per family
 * because Redis and Valkey differ in commands and options (ADR-001).
 *
 * Preconditions: none. Backed by the `server` field of the `HELLO` reply
 * (ARFA 1.3 E-003), which `fromHello()` maps.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\ServerFamily;
 *
 * assert(ServerFamily::fromHello('valkey') === ServerFamily::Valkey);
 * assert(ServerFamily::fromHello('redis') === ServerFamily::Redis);
 * ```
 *
 * References: ADR-001; ADR-006; SPEC-001 §5.2.
 *
 * @api
 */
enum ServerFamily: string
{
    case Redis = 'redis';
    case Valkey = 'valkey';

    /**
     * The family a `HELLO` reply reports; any other server name (a proxy, a
     * compatible fork) is read as Redis, whose command set is the reference.
     */
    public static function fromHello(string $server): self
    {
        return self::tryFrom(strtolower($server)) ?? self::Redis;
    }
}
