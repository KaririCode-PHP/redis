<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

use KaririCode\Redis\ValueObject\Reply\Push;

/**
 * Whether a complete frame answers a command or was pushed by the server
 * outside the request-reply order (ADR-004).
 *
 * Preconditions: none.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\FrameKind;
 * use KaririCode\Redis\Core\Protocol\Parser;
 *
 * $parser = new Parser();
 * $parser->feed("+PONG\r\n>2\r\n+invalidate\r\n*0\r\n");
 * assert($parser->next()?->kind === FrameKind::Reply);
 * assert($parser->next()?->kind === FrameKind::Push);
 * ```
 *
 * References: RESP3 specification ("Push type"); ADR-004.
 *
 * @api
 */
enum FrameKind
{
    case Reply;
    case Push;
}
