<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Enum\FrameKind;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\Reply\Push;

/**
 * One complete top-level frame read from a connection: the reply to the
 * oldest pending command, or a push; with the attributes that preceded its
 * parts, which never change the value (ADR-004).
 *
 * Preconditions: built by the parser only.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Frame;
 * use KaririCode\Redis\Core\Protocol\Parser;
 * use KaririCode\Redis\Enum\FrameKind;
 *
 * $parser = new Parser();
 * $parser->feed("+OK\r\n");
 * $frame = $parser->next();
 * assert($frame instanceof Frame && !$frame->isPush());
 * assert($frame->kind === FrameKind::Reply && $frame->value === 'OK');
 * ```
 *
 * References: RESP3 specification ("Attribute type", "Push type"); ADR-004.
 *
 * @api
 */
final readonly class Frame
{
    /** @param list<Map> $attributes */
    public function __construct(
        public mixed $value,
        public FrameKind $kind,
        public array $attributes = [],
    ) {}

    public function isPush(): bool
    {
        return $this->kind === FrameKind::Push;
    }
}
