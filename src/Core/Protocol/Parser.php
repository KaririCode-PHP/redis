<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Protocol;

use KaririCode\Redis\Configuration\ParserLimits;
use KaririCode\Redis\Enum\FrameKind;
use KaririCode\Redis\Enum\ParseSignal;
use KaririCode\Redis\Exception\ProtocolViolationException;
use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\Reply\BigNumber;
use KaririCode\Redis\ValueObject\Reply\ErrorReply;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\Reply\Push;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;

/**
 * Reads RESP2 and RESP3 frames from the bytes a connection receives, in any
 * split: `feed()` appends what arrived, `next()` returns the next complete
 * frame or null when more bytes are needed. Every frame is validated against
 * the specification and bounded by `ParserLimits` before its payload is
 * buffered (ADR-004, ADR-005).
 *
 * Preconditions: one parser per connection, fed the connection's bytes in
 * order. After a `ProtocolViolationException` the stream position is
 * unknown: discard the parser with its connection (ADR-008).
 *
 * Thread-safety: holds the connection's unread bytes; confined to the
 * connection that owns it (§12).
 *
 * Side effects: none; it never reads a socket.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Protocol\Parser;
 *
 * $parser = new Parser();
 * $parser->feed("*2\r\n:1\r\n$5\r\nhel");
 * assert($parser->next() === null);
 * $parser->feed("lo\r\n");
 * assert($parser->next()?->value === [1, 'hello']);
 * ```
 *
 * References: RESP3 specification; redis.io "Redis serialization protocol
 * specification"; ADR-004; ADR-005; SPEC-001 §4.
 *
 * @api
 */
final class Parser
{
    private const string CRLF = "\r\n";
    private const int COMPACT_AFTER = 65_536;
    private const string STREAMABLE_TYPES = '*~%';
    /** The aggregates whose length counts pairs: maps and attributes. */
    private const string PAIRED_TYPES = '%|';
    /** Every type byte of RESP2 and RESP3, the end of a streamed aggregate (`.`) included. */
    private const string TYPES = '+-:,#(_$!=*~>%|.';

    private string $buffer = '';
    private int $offset = 0;
    private int $consumed = 0;
    private int $lineEnd = 0;

    /** @var list<OpenAggregate> */
    private array $stack = [];

    /** @var list<Map> */
    private array $attributes = [];

    public function __construct(
        private readonly ParserLimits $limits = new ParserLimits(),
    ) {}

    /** Appends bytes received from the connection, in order. */
    public function feed(string $bytes): void
    {
        $this->buffer .= $bytes;
    }

    /**
     * The next complete frame, or null when the buffered bytes end inside
     * one.
     *
     * @throws ProtocolViolationException when the bytes break the specification or a limit
     *
     * @phpstan-impure
     */
    public function next(): ?Frame
    {
        while (true) {
            $step = $this->step();
            if ($step === ParseSignal::NeedMore) {
                $this->compact();

                return null;
            }
            if ($step === ParseSignal::Opened) {
                continue;
            }

            $frame = $this->complete($step);
            if ($frame !== null) {
                $this->compact();

                return $frame;
            }
        }
    }

    /** True when no partial frame is buffered: the stream is between frames. */
    public function isBetweenFrames(): bool
    {
        return $this->stack === [] && $this->offset >= strlen($this->buffer);
    }

    /** Bytes received and not yet parsed; elements already read into an open aggregate are not counted. */
    public function bufferedBytes(): int
    {
        return strlen($this->buffer) - $this->offset;
    }

    /** Reads one token: a complete value, the opening of an aggregate, or the need for more bytes. */
    private function step(): mixed
    {
        $type = $this->buffer[$this->offset] ?? null;
        if ($type === null) {
            return ParseSignal::NeedMore;
        }

        $top = $this->top();
        if ($top !== null && $top->type === OpenAggregate::STREAMED_STRING) {
            return $this->streamedChunk($top, $type);
        }
        if (!str_contains(self::TYPES, $type)) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: sprintf('unknown type byte 0x%02X', ord($type)),
            );
        }

        $line = $this->line();
        if ($line === null) {
            return ParseSignal::NeedMore;
        }

        return match ($type) {
            '+' => $this->commit($line),
            '-' => $this->commit(ErrorReply::parse($line)),
            ':' => $this->commit($this->integer($line)),
            ',' => $this->commit($this->double($line)),
            '#' => $this->commit($this->boolean($line)),
            '(' => $this->commit(new BigNumber($this->bigNumber($line))),
            '_' => $this->commit($this->null($line)),
            '$', '!', '=' => $this->blob($type, $line),
            '*', '~', '>', '%', '|' => $this->aggregate($type, $line),
            default => $this->endStream($line),
        };
    }

    /**
     * The current header line without its type byte, or null when its CRLF
     * has not arrived; the type byte itself is known to be there.
     */
    private function line(): ?string
    {
        $end = strpos(haystack: $this->buffer, needle: self::CRLF, offset: $this->offset);
        $length = ($end === false ? strlen($this->buffer) : $end) - $this->offset - 1;
        if ($length > $this->limits->lineBytes) {
            throw ProtocolViolationException::limitExceeded(
                limit: 'line',
                announced: $length,
                maximum: $this->limits->lineBytes,
            );
        }
        if ($end === false) {
            return null;
        }

        $this->lineEnd = $end + 2;

        return substr(string: $this->buffer, offset: $this->offset + 1, length: $end - $this->offset - 1);
    }

    private function commit(mixed $value): mixed
    {
        $this->offset = $this->lineEnd;

        return $value;
    }

    private function blob(string $type, string $line): mixed
    {
        if ($type === '$' && $line === '?') {
            return $this->open(OpenAggregate::streamed(OpenAggregate::STREAMED_STRING));
        }
        if ($type === '$' && $line === '-1') {
            return $this->commit(null);
        }

        $payload = $this->payload($this->length($line, 'bulk'));
        if ($payload === null) {
            return ParseSignal::NeedMore;
        }

        return match ($type) {
            '!' => ErrorReply::parse($payload),
            '=' => $this->verbatim($payload),
            default => $payload,
        };
    }

    /** The payload after the header, or null when it has not fully arrived. */
    private function payload(int $length): ?string
    {
        $start = $this->lineEnd;
        if (strlen($this->buffer) < $start + $length + 2) {
            return null;
        }
        if (substr(string: $this->buffer, offset: $start + $length, length: 2) !== self::CRLF) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: "a payload of {$length} bytes is not followed by CRLF",
            );
        }

        $this->offset = $start + $length + 2;

        return substr(string: $this->buffer, offset: $start, length: $length);
    }

    private function aggregate(string $type, string $line): mixed
    {
        if ($type === '>' && $this->stack !== []) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a push inside an aggregate',
            );
        }
        if ($line === '?') {
            return $this->openStream($type);
        }
        if ($type === '*' && $line === '-1') {
            return $this->commit(null);
        }

        $elements = $this->length($line, 'aggregate') * (str_contains(self::PAIRED_TYPES, $type) ? 2 : 1);
        if ($elements > $this->limits->aggregateElements) {
            throw ProtocolViolationException::limitExceeded(
                limit: 'aggregate',
                announced: $elements,
                maximum: $this->limits->aggregateElements,
            );
        }

        $aggregate = OpenAggregate::counted($type, $elements);
        if ($elements === 0) {
            $this->offset = $this->lineEnd;

            return $this->close($aggregate);
        }

        return $this->open($aggregate);
    }

    /** Opens an aggregate whose length comes later, ended by `.`: RESP3 streams arrays, sets and maps only. */
    private function openStream(string $type): ParseSignal
    {
        if (!str_contains(self::STREAMABLE_TYPES, $type)) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a streamed aggregate other than an array, a set or a map',
            );
        }

        return $this->open(OpenAggregate::streamed($type));
    }

    private function open(OpenAggregate $aggregate): ParseSignal
    {
        if (count($this->stack) >= $this->limits->depth) {
            throw ProtocolViolationException::limitExceeded(
                limit: 'depth',
                announced: count($this->stack) + 1,
                maximum: $this->limits->depth,
            );
        }

        $this->offset = $this->lineEnd;
        $this->stack[] = $aggregate;

        return ParseSignal::Opened;
    }

    private function streamedChunk(OpenAggregate $string, string $type): mixed
    {
        if ($type !== ';') {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a streamed string chunk must start with ";"',
            );
        }

        $line = $this->line();
        if ($line === null) {
            return ParseSignal::NeedMore;
        }

        $length = $this->length($line, 'bulk');
        if ($length === 0) {
            $this->offset = $this->lineEnd;
            array_pop($this->stack);

            return $string->text;
        }

        $chunk = $this->payload($length);
        if ($chunk === null) {
            return ParseSignal::NeedMore;
        }

        $total = $string->addChunk($chunk);
        if ($total > $this->limits->bulkBytes) {
            throw ProtocolViolationException::limitExceeded(
                limit: 'bulk',
                announced: $total,
                maximum: $this->limits->bulkBytes,
            );
        }

        return ParseSignal::Opened;
    }

    private function endStream(string $line): mixed
    {
        $top = $this->top();
        if ($line !== '' || $top === null || !$top->isStreamed) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: '"." outside a streamed aggregate',
            );
        }

        $this->offset = $this->lineEnd;
        array_pop($this->stack);

        return $this->close($top);
    }

    /** Attaches a value to the open aggregates; returns the frame when the top level completes. */
    private function complete(mixed $value): ?Frame
    {
        for ($top = $this->top(); $top !== null; $top = $this->top()) {
            if (!$top->add($value)) {
                return null;
            }

            array_pop($this->stack);
            $value = $this->close($top);
            if ($value === ParseSignal::Opened) {
                return null;
            }
        }

        $frame = new Frame(
            value: $value,
            kind: $value instanceof Push ? FrameKind::Push : FrameKind::Reply,
            attributes: $this->attributes,
        );
        $this->attributes = [];

        return $frame;
    }

    /** The value of a complete aggregate; an attribute is kept aside and yields no value. */
    private function close(OpenAggregate $aggregate): mixed
    {
        if (str_contains(self::PAIRED_TYPES, $aggregate->type) && count($aggregate->items) % 2 !== 0) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a map with an odd number of elements',
            );
        }

        return match ($aggregate->type) {
            '%' => Map::fromPairs($aggregate->items),
            '|' => $this->keepAttribute(Map::fromPairs($aggregate->items)),
            '>' => $this->push($aggregate->items),
            default => $aggregate->items,
        };
    }

    private function keepAttribute(Map $attribute): ParseSignal
    {
        $this->attributes[] = $attribute;

        return ParseSignal::Opened;
    }

    /** @param list<mixed> $items */
    private function push(array $items): Push
    {
        $kind = array_shift($items);
        if (!is_string($kind)) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a push whose first element is not a string',
            );
        }

        return new Push($kind, $items);
    }

    private function length(string $line, string $limit): int
    {
        $length = $this->integer($line);
        if ($length < 0) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: "a negative length {$length}",
            );
        }
        if ($limit === 'bulk' && $length > $this->limits->bulkBytes) {
            throw ProtocolViolationException::limitExceeded(
                limit: 'bulk',
                announced: $length,
                maximum: $this->limits->bulkBytes,
            );
        }

        return $length;
    }

    private function integer(string $line): int
    {
        if ((string) (int) $line !== $line) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'an integer that is not canonical decimal or overflows 64 bits',
            );
        }

        return (int) $line;
    }

    private function double(string $line): float
    {
        if (preg_match('/\A-?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?\z/', $line) === 1) {
            return (float) $line;
        }

        $lower = strtolower($line);

        return match (true) {
            $lower === 'inf' => INF,
            $lower === '-inf' => -INF,
            preg_match('/\A-?nan(?:\([^)]*\))?\z/', $lower) === 1 => NAN,
            default => throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a double outside the RESP3 grammar',
            ),
        };
    }

    private function boolean(string $line): bool
    {
        return match ($line) {
            't' => true,
            'f' => false,
            default => throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a boolean other than "t" or "f"',
            ),
        };
    }

    private function bigNumber(string $line): string
    {
        $digits = str_starts_with($line, '-') ? substr($line, 1) : $line;
        if ($digits === '' || strspn($digits, '0123456789') !== strlen($digits)) {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a big number with non-decimal characters',
            );
        }

        return $line;
    }

    private function null(string $line): null
    {
        if ($line !== '') {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a null with content',
            );
        }

        return null;
    }

    private function verbatim(string $payload): VerbatimString
    {
        if (strlen($payload) < 4 || $payload[3] !== ':') {
            throw ProtocolViolationException::malformedFrame(
                offset: $this->position(),
                rule: 'a verbatim string without a three-byte format and ":"',
            );
        }

        return new VerbatimString(substr(string: $payload, offset: 0, length: 3), substr($payload, 4));
    }

    /** The offset of the cursor in the whole stream, compacted bytes included: where an error is reported. */
    private function position(): int
    {
        return $this->consumed + $this->offset;
    }

    /** The innermost aggregate still open, or null between top-level values. */
    private function top(): ?OpenAggregate
    {
        $last = array_key_last($this->stack);

        return $last === null ? null : $this->stack[$last];
    }

    /** Drops consumed bytes once enough have accumulated, so a long stream does not copy its tail per frame. */
    private function compact(): void
    {
        if ($this->offset < self::COMPACT_AFTER && $this->offset < strlen($this->buffer)) {
            return;
        }

        $this->consumed += $this->offset;
        $this->buffer = substr($this->buffer, $this->offset);
        $this->offset = 0;
    }
}
