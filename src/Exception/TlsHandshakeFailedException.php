<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4623: the TLS handshake failed: the server's certificate did not
 * verify against the trusted authorities, it was issued for another
 * name, or no protocol version was common. OpenSSL's words are in the
 * diagnostics. Nothing was sent.
 *
 * The Runtime family (ADR-027): the server's certificate is its
 * operator's to fix as often as the client's settings are, and a circuit
 * breaker counts it.
 *
 * Preconditions: built only through the named constructor, at the line
 * that found the fault, with the diagnostics of the exchange: the node, the
 * command's name and the budget, never an argument (errata E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         $client->get('session:42');
 *     } catch (TlsHandshakeFailedException $e) {
 *         $e->diagnostics->systemError; // '... error:0A000086:SSL routines::certificate verify failed'
 *     }
 *
 * References: ADR-007; ADR-008; ADR-009; ADR-027; SPEC-001 §6, §8.5, §9.1, §9.3.
 *
 * @api
 */
final class TlsHandshakeFailedException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the exchange that failed. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::TlsHandshakeFailed, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function withNode(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The TLS handshake with the node failed: its certificate, its name or the protocol version was refused; nothing was sent.');
    }
}
