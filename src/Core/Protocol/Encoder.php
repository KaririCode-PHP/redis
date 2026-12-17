<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Protocol;

use KaririCode\Redis\ValueObject\Command;

/**
 * Writes commands as the protocol requires: a RESP array of bulk strings,
 * each length counted in bytes. No argument is ever written inline, so a CR
 * or LF inside a value is data and can never start another command, on any
 * path: single commands, pipelines and transactions alike (ADR-005).
 *
 * Preconditions: none; `Command` already rejected invalid names and NaN.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Command;
 * use KaririCode\Redis\Core\Protocol\Encoder;
 *
 * $bytes = (new Encoder())->encode(Command::of('SET', "a\r\nb", 1.5));
 * assert($bytes === "*3\r\n$3\r\nSET\r\n$4\r\na\r\nb\r\n$3\r\n1.5\r\n");
 * ```
 *
 * References: redis.io "Redis serialization protocol specification"
 * ("Sending commands to a Redis server"); GHSA-w6f5-v2h6-g786; ADR-005;
 * SPEC-001 §4.1.
 *
 * @api
 */
final readonly class Encoder
{
    public function encode(Command $command): string
    {
        $words = $command->words();
        $bytes = '*' . count($words) . "\r\n";
        foreach ($words as $word) {
            $bytes .= '$' . strlen($word) . "\r\n" . $word . "\r\n";
        }

        return $bytes;
    }

    /** Several commands as one write, in order: a pipeline. */
    public function encodeAll(Command ...$commands): string
    {
        $bytes = '';
        foreach ($commands as $command) {
            $bytes .= $this->encode($command);
        }

        return $bytes;
    }
}
