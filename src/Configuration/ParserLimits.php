<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Redis\Exception\ConfigurationException;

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
 * Example: `new ParserLimits(bulkBytes: 64 * 1024 * 1024)` for a client that
 * never stores values above 64 MB.
 *
 * References: ADR-005; SPEC-001 §4.3.
 *
 * @api
 */
final readonly class ParserLimits
{
    /** @throws ConfigurationException when a limit is below 1 */
    public function __construct(
        public int $bulkBytes = 536_870_912,
        public int $lineBytes = 65_536,
        public int $aggregateElements = 16_777_216,
        public int $depth = 64,
    ) {
        $limits = ['bulkBytes' => $bulkBytes, 'lineBytes' => $lineBytes, 'aggregateElements' => $aggregateElements, 'depth' => $depth];
        /** @var string|null $invalid */
        $invalid = array_find_key($limits, static fn(int $value): bool => $value < 1);
        if ($invalid !== null) {
            throw ConfigurationException::invalidOption("limits.{$invalid}", 'at least 1');
        }
    }
}
