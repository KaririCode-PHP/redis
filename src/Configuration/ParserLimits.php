<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Redis\Exception\InvalidOptionException;

/**
 * How much a reply may announce before the parser refuses it: the bound that
 * keeps a misbehaving or hostile server from exhausting the process's memory
 * (ADR-005).
 *
 * Preconditions: every limit is at least 1; the defaults follow SPEC-001
 * §4.3 (512 MB bulk strings, the server's own default bound).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\ParserLimits;
 * use KaririCode\Redis\Exception\InvalidOptionException;
 *
 * $limits = new ParserLimits(bulkBytes: 1024, depth: 8);
 * assert($limits->bulkBytes === 1024 && $limits->depth === 8);
 * try {
 *     new ParserLimits(depth: 0);
 *     assert(false);
 * } catch (InvalidOptionException) {
 *     // A zero depth is invalid.
 * }
 * ```
 *
 * References: ADR-005; SPEC-001 §4.3.
 *
 * @api
 */
final readonly class ParserLimits
{
    /** @throws InvalidOptionException when a limit is below 1 */
    public function __construct(
        public int $bulkBytes = 536_870_912,
        public int $lineBytes = 65_536,
        public int $aggregateElements = 16_777_216,
        public int $depth = 64,
    ) {
        if ($bulkBytes < 1) {
            throw InvalidOptionException::limitBelowOne('bulkBytes');
        }
        if ($lineBytes < 1) {
            throw InvalidOptionException::limitBelowOne('lineBytes');
        }
        if ($aggregateElements < 1) {
            throw InvalidOptionException::limitBelowOne('aggregateElements');
        }
        if ($depth < 1) {
            throw InvalidOptionException::limitBelowOne('depth');
        }
    }
}
