<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * The RESP version a connection asks for in its handshake (ADR-004): `Auto`
 * asks for RESP3 and falls back to RESP2 when the server cannot switch,
 * `Resp3` refuses servers that cannot switch (RD_4653), `Resp2` never asks.
 *
 * Preconditions: none; the cases are constants.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\Protocol;
 * use KaririCode\Redis\Configuration\ClientConfig;
 *
 * $config = ClientConfig::fromDsn('redis://localhost?protocol=3');
 * assert($config->protocol === Protocol::Resp3);
 * assert(ClientConfig::fromDsn('redis://localhost')->protocol === Protocol::Auto);
 * ```
 *
 * References: ADR-004; SPEC-001 §4.5, §10.1, §10.3.
 *
 * @api
 */
enum Protocol
{
    case Auto;
    case Resp3;
    case Resp2;
}
