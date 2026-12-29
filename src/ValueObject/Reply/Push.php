<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject\Reply;

/**
 * Out-of-band data the server pushed on a RESP3 connection: a Pub/Sub
 * message, a subscription confirmation, a client-side cache invalidation.
 * It is never the reply to a command; the connection hands it to its push
 * listener (ADR-004, ADR-018).
 *
 * Preconditions: `kind` is the first element of the push, a string such as
 * `message`, `smessage` or `invalidate`; `data` holds the remaining
 * elements.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Reply\Push;
 * use KaririCode\Redis\Core\Protocol\Parser;
 *
 * $parser = new Parser();
 * $parser->feed(">3\r\n+message\r\n+news\r\n+hello\r\n");
 * $frame = $parser->next();
 * assert($frame?->isPush() === true);
 * $reply = $frame->value;
 * assert($reply instanceof Push && $reply->kind === 'message' && $reply->data === ['news', 'hello']);
 * ```
 *
 * References: RESP3 specification ("Push type"); ADR-004; ADR-018.
 *
 * @api
 */
final readonly class Push
{
    /** @param list<mixed> $data */
    public function __construct(
        public string $kind,
        public array $data,
    ) {}
}
