<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject\Reply;

/**
 * A RESP3 verbatim string: text meant to be shown to a person as it is, with
 * the three-letter format the server declares (`txt` for plain text, `mkd`
 * for Markdown), such as the output of `LATENCY DOCTOR` or `INFO`.
 *
 * Preconditions: `format` has exactly three bytes.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `(new VerbatimString('txt', 'Some string'))->text === 'Some string'`.
 *
 * References: RESP3 specification ("Verbatim string"); ADR-004.
 *
 * @api
 */
final readonly class VerbatimString
{
    public function __construct(
        public string $format,
        public string $text,
    ) {}
}
