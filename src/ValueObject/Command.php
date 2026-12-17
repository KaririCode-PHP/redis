<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Exception\ArgumentRefusedException;
use KaririCode\Redis\Exception\InvalidCommandNameException;

/**
 * One command as it will be sent: its name and its arguments in protocol
 * order. Integers are written in decimal and floats in the shortest decimal
 * that reads back as the same float (`0.1`, `1.0e+100`), `inf` and `-inf`
 * for infinities, whatever the `precision` and locale settings; keys can be
 * marked with `Key` for commands the catalog does not know (ADR-005,
 * ADR-006).
 *
 * Preconditions: the name starts with a letter and holds letters, digits,
 * dots, underscores or hyphens (`GET`, `JSON.SET`, `CLIENT`); a subcommand
 * is the first argument (`Command::of('CLIENT', 'SETINFO', ...)`). Floats
 * are finite or infinite, never NaN.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Command;
 *
 * $command = Command::of('set', 'user:1', 'Ana', 'EX', 60);
 * assert($command->name === 'SET');
 * assert($command->words() === ['SET', 'user:1', 'Ana', 'EX', '60']);
 * ```
 *
 * References: redis.io "Redis serialization protocol specification"
 * ("Sending commands to a Redis server"); ADR-005; SPEC-001 §4.1.
 *
 * @api
 */
final readonly class Command
{
    /** Significant digits that always read back as the same IEEE 754 double. */
    private const int FLOAT_DIGITS = 17;

    /** @param list<string|int|float|Key> $arguments */
    private function __construct(
        public string $name,
        public array $arguments,
    ) {}

    /** @throws InvalidCommandNameException when the name is not one word of letters, digits, dots, underscores and hyphens
     * @throws ArgumentRefusedException when a float is NaN */
    public static function of(string $name, string|int|float|Key ...$arguments): self
    {
        if (preg_match('/\A[A-Za-z][A-Za-z0-9._-]*\z/', $name) !== 1) {
            throw InvalidCommandNameException::notAName();
        }

        $canonical = strtoupper($name);
        if (array_any($arguments, static fn(mixed $argument): bool => is_float($argument) && is_nan($argument))) {
            throw ArgumentRefusedException::notANumber($canonical);
        }

        return new self($canonical, array_values($arguments));
    }

    /**
     * The words sent on the wire: the name, then each argument as bytes.
     *
     * @return list<string>
     */
    public function words(): array
    {
        $words = [$this->name];
        foreach ($this->arguments as $argument) {
            $words[] = self::word($argument);
        }

        return $words;
    }

    /**
     * The argument positions marked with `Key`, counted in `words()`.
     *
     * @return list<int>
     */
    public function markedKeys(): array
    {
        $positions = [];
        foreach ($this->arguments as $index => $argument) {
            if ($argument instanceof Key) {
                $positions[] = $index + 1;
            }
        }

        return $positions;
    }

    private static function word(string|int|float|Key $argument): string
    {
        return match (true) {
            $argument instanceof Key => $argument->name,
            is_string($argument) => $argument,
            is_int($argument) => (string) $argument,
            $argument === INF => 'inf',
            $argument === -INF => '-inf',
            default => self::decimal($argument),
        };
    }

    /**
     * The shortest decimal that reads back as the float. `%h` ignores the
     * locale, so a comma never replaces the point.
     */
    private static function decimal(float $value): string
    {
        for ($digits = 1; ; ++$digits) {
            $text = sprintf('%.' . $digits . 'h', $value);
            if ($digits === self::FLOAT_DIGITS || (float) $text === $value) {
                return $text;
            }
        }
    }
}
