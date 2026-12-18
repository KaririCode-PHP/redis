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
 * Example: `new ClientConfig(protocol: Protocol::Resp3)` for a client that
 * relies on pushes or client-side caching.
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
