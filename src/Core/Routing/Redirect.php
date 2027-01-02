<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Core\Catalog\HashSlot;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;

/**
 * Where a cluster node sends a command it does not serve (SPEC-001 §7.3):
 * `MOVED`, the slot's new owner, or `ASK`, the node that holds it while it
 * migrates, for this command alone.
 *
 * Preconditions: none; an error that is not a well-formed redirect reads as
 * none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Routing\Redirect;
 * use KaririCode\Redis\ValueObject\Endpoint;
 * use KaririCode\Redis\ValueObject\Reply\ErrorReply;
 *
 * $from = Endpoint::tcp('10.0.0.1', 7000);
 * $moved = Redirect::from(ErrorReply::parse('MOVED 3999 10.0.0.2:7001'), $from);
 * assert($moved?->slot === 3999 && !$moved->isAsk && $moved->node->label() === '10.0.0.2:7001');
 * assert(Redirect::from(ErrorReply::parse('ASK 3999 :7002'), $from)?->node->label() === '10.0.0.1:7002');
 * ```
 *
 * References: ADR-011; SPEC-001 §7.3; redis.io "Redis cluster
 * specification", "Moved redirection" and "ASK redirection".
 *
 * @internal
 */
final readonly class Redirect
{
    private function __construct(
        public bool $isAsk,
        public int $slot,
        public Endpoint $node,
    ) {}

    /**
     * The redirect $error names, an empty host being $from's own (the
     * server writes an IPv6 address without brackets); null for any other
     * error.
     */
    public static function from(ErrorReply $error, Endpoint $from): ?self
    {
        if (preg_match(pattern: '/\A(MOVED|ASK) ([0-9]{1,5}) (.*):([0-9]{1,5})\z/', subject: $error->message, matches: $match) !== 1) {
            return null;
        }

        $host = $match[3] === '' ? $from->host : $match[3];
        $slot = (int) $match[2];
        $port = (int) $match[4];
        if ($slot >= HashSlot::COUNT || !Endpoint::isTcpAddress($host, $port)) {
            return null;
        }

        return new self(isAsk: $match[1] === 'ASK', slot: $slot, node: Endpoint::tcp($host, $port));
    }
}
