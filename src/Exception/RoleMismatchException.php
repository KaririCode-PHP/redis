<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\RuntimeException as RuntimeFailure;
use KaririCode\Redis\ValueObject\Diagnostics;

/**
 * RD_4732: the node a Sentinel named answered `ROLE` with another role
 * than the one the client asked for, every time until the operation's
 * deadline (SPEC-001 §7.2): a Sentinel that still names the old primary,
 * or a failover that has not ended.
 *
 * Once the Sentinels agree, a later call finds the right node: the
 * Runtime family (ADR-027).
 *
 * Preconditions: built only through the named constructor, in the
 * handshake that read the role; the diagnostics carry the role the node
 * answered, in the server's words.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *     try {
 *         $client->set('greeting', 'hello');
 *     } catch (RoleMismatchException $e) {
 *         $e->diagnostics->node;        // the address the Sentinels kept naming
 *         $e->diagnostics->serverError; // 'slave'
 *     }
 *
 * References: ADR-010; ADR-027; SPEC-001 §7.2, §9.1; redis.io "Sentinel
 * client spec", step 3.
 *
 * @api
 */
final class RoleMismatchException extends RuntimeFailure implements ExchangeFailure
{
    /** What the client knew of the handshake that read the role. */
    public readonly Diagnostics $diagnostics;

    private function __construct(Diagnostics $diagnostics, string $rule)
    {
        parent::__construct(errorCode: RedisCode::RoleMismatch, message: $rule);
        $this->diagnostics = $diagnostics;
    }

    public static function notPrimary(Diagnostics $diagnostics): self
    {
        return new self($diagnostics, 'The node the Sentinels named did not answer ROLE as a primary before the deadline.');
    }
}
