<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Command;

use DateTimeImmutable;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\ExpiryOutcome;
use KaririCode\Redis\Enum\PersistOutcome;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\Endpoint;
use KaririCode\Redis\ValueObject\Expiration;
use KaririCode\Redis\ValueObject\HashFields;
use KaririCode\Redis\ValueObject\ListPop;
use KaririCode\Redis\ValueObject\Reply\Map;
use KaririCode\Redis\ValueObject\Reply\VerbatimString;
use KaririCode\Redis\ValueObject\ScoredMember;
use KaririCode\Redis\ValueObject\SortedSetPop;

/**
 * Reads the value of a reply (ADR-004) as the one shape a typed method
 * documents (ADR-015, ADR-026), the same in RESP2 and RESP3: a number that
 * RESP3 sends as a double and RESP2 as a string is a float in both, a
 * verbatim string is its text, and a yes-or-no integer is a bool. A value
 * of another shape is RD_4652, with the execution `Executed`: the command
 * ran, and its reply cannot be read as documented.
 *
 * Preconditions: the value comes from `Connection::valueOf()`, after any
 * error reply was thrown as its exception.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Command\ReplyShape;
 * use KaririCode\Redis\ValueObject\Command;
 *
 * $shape = new ReplyShape('127.0.0.1:6379');
 * $score = Command::of('ZSCORE', 'board', 'ana');
 * assert($shape->number($score, '1.5') === 1.5 && $shape->number($score, 1.5) === 1.5);
 * assert($shape->nullableText(Command::of('GET', 'k'), null) === null);
 * ```
 *
 * References: ADR-004; ADR-014; ADR-015; ADR-026; SPEC-001 §8.1, §9.1,
 * §15 (S31, S32).
 *
 * @internal
 */
final readonly class ReplyShape
{
    /** How the server writes the infinities of a score in RESP2. */
    private const array INFINITIES = ['inf' => INF, '+inf' => INF, '-inf' => -INF];

    /** The code of a field, or a key, that does not exist. */
    private const int MISSING_FIELD = -2;

    /** The flags of a node that a Sentinel, or most of them, take for down. */
    private const array DOWN = ['s_down', 'o_down'];

    /** @param string $node the node that replies, as `Endpoint::label()` writes it, for the diagnostics */
    public function __construct(
        private string $node,
    ) {}

    /**
     * A string: a bulk or simple string, or a verbatim string's text.
     *
     * @throws UnexpectedReplyException
     */
    public function text(Command $command, mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            $value instanceof VerbatimString => $value->text,
            default => $this->unreadable($command),
        };
    }

    /**
     * A string, or null for a missing value (S31).
     *
     * @throws UnexpectedReplyException
     */
    public function nullableText(Command $command, mixed $value): ?string
    {
        return $value === null ? null : $this->text($command, $value);
    }

    /**
     * Each element as a string or null, in the server's order.
     *
     * @return list<?string>
     *
     * @throws UnexpectedReplyException
     */
    public function nullableTexts(Command $command, mixed $value): array
    {
        if (!is_array($value)) {
            $this->unreadable($command);
        }

        return array_values(array_map(fn(mixed $element): ?string => $this->nullableText($command, $element), $value));
    }

    /**
     * The address a Sentinel names for a service (`SENTINEL
     * get-master-addr-by-name`): the host and the port of its primary, or
     * null when the Sentinel knows no primary by that name (SPEC-001 §7.2).
     *
     * @throws UnexpectedReplyException
     */
    public function primaryAddress(Command $command, mixed $value): ?Endpoint
    {
        if ($value === null) {
            return null;
        }

        $parts = $this->texts($command, $value);

        return count($parts) === 2 ? $this->address(command: $command, host: $parts[0], port: $parts[1]) : $this->unreadable($command);
    }

    /**
     * The addresses of the replicas a Sentinel lists for a service
     * (`SENTINEL replicas`), without those it takes for down (`s_down`,
     * `o_down`): a node that is gone for good stays listed. Its other flags
     * and the state of each link are up to ten seconds old, so `ROLE` says
     * the rest when the node is opened (SPEC-001 §7.2).
     *
     * @return list<Endpoint>
     *
     * @throws UnexpectedReplyException
     */
    public function replicaAddresses(Command $command, mixed $value): array
    {
        if (!is_array($value)) {
            $this->unreadable($command);
        }

        $addresses = [];
        foreach (array_map(fn(mixed $replica): HashFields => $this->fields($command, $replica), $value) as $replica) {
            $flags = $replica->get('flags') ?? $this->unreadable($command);
            if (array_intersect(self::DOWN, explode(',', $flags)) === []) {
                $addresses[] = $this->address(command: $command, host: $replica->get('ip') ?? '', port: $replica->get('port') ?? '');
            }
        }

        return $addresses;
    }

    /**
     * Each element as a string, in the server's order.
     *
     * @return list<string>
     *
     * @throws UnexpectedReplyException
     */
    public function texts(Command $command, mixed $value): array
    {
        if (!is_array($value)) {
            $this->unreadable($command);
        }

        return array_values(array_map(fn(mixed $element): string => $this->text($command, $element), $value));
    }

    /**
     * The server's clock from `TIME`'s seconds and microseconds, in UTC.
     *
     * @throws UnexpectedReplyException
     */
    public function clock(Command $command, mixed $value): DateTimeImmutable
    {
        $parts = $this->texts($command, $value);
        $clock = count($parts) === 2 && ctype_digit(implode('', $parts))
            ? DateTimeImmutable::createFromFormat('U.u', $parts[0] . '.' . str_pad(string: $parts[1], length: 6, pad_string: '0', pad_type: STR_PAD_LEFT))
            : false;

        return $clock === false ? $this->unreadable($command) : $clock;
    }

    /**
     * `INFO`'s report: each `# Section` line opens a section, named in
     * lower case, and each `field:value` line below it is one field; a
     * field before any section goes under the empty name.
     *
     * @return array<string, array<string, string>>
     *
     * @throws UnexpectedReplyException
     */
    public function report(Command $command, mixed $value): array
    {
        $report = [];
        $section = '';
        foreach (explode("\n", str_replace(search: "\r\n", replace: "\n", subject: $this->text($command, $value))) as $line) {
            $colon = strpos($line, ':');
            if (str_starts_with($line, '# ')) {
                $section = strtolower(substr($line, 2));
                $report[$section] ??= [];
            } elseif ($colon !== false) {
                $report[$section][substr(string: $line, offset: 0, length: $colon)] = substr($line, $colon + 1);
            }
        }

        return $report;
    }

    /**
     * A page of a `SCAN`: the next cursor, `0` at the end, and the
     * elements found.
     *
     * @return array{string, list<string>}
     *
     * @throws UnexpectedReplyException
     */
    public function page(Command $command, mixed $value): array
    {
        if (!is_array($value) || count($value) !== 2) {
            $this->unreadable($command);
        }

        return [$this->text($command, $value[0] ?? null), $this->texts($command, $value[1] ?? null)];
    }

    /**
     * A hash's fields and values: a RESP3 map, or RESP2's flat list of
     * names and values.
     *
     * @throws UnexpectedReplyException
     */
    public function fields(Command $command, mixed $value): HashFields
    {
        if ($value instanceof Map) {
            $value = array_merge(...array_map(
                static fn(mixed $name, mixed $field): array => [$name, $field],
                $value->keys(),
                $value->values(),
            ));
        }

        return $this->paired($command, $this->texts($command, $value));
    }

    /**
     * A page of an `HSCAN`: the next cursor, `0` at the end, and the fields
     * and values found.
     *
     * @return array{string, HashFields}
     *
     * @throws UnexpectedReplyException
     */
    public function fieldsPage(Command $command, mixed $value): array
    {
        [$cursor, $flat] = $this->page($command, $value);

        return [$cursor, $this->paired($command, $flat)];
    }

    /**
     * What an `HEXPIRE` of any form did to each field asked, in their order.
     *
     * @return list<ExpiryOutcome>
     *
     * @throws UnexpectedReplyException
     */
    public function expiryOutcomes(Command $command, mixed $value, int $asked): array
    {
        return array_map(fn(int $code): ExpiryOutcome => match ($code) {
            -2 => ExpiryOutcome::Missing,
            0 => ExpiryOutcome::ConditionNotMet,
            1 => ExpiryOutcome::Set,
            2 => ExpiryOutcome::Deleted,
            default => $this->unreadable($command),
        }, $this->perField(command: $command, value: $value, asked: $asked));
    }

    /**
     * What `HPERSIST` did to each field asked, in their order.
     *
     * @return list<PersistOutcome>
     *
     * @throws UnexpectedReplyException
     */
    public function persistOutcomes(Command $command, mixed $value, int $asked): array
    {
        return array_map(fn(int $code): PersistOutcome => match ($code) {
            -2 => PersistOutcome::Missing,
            -1 => PersistOutcome::NoExpiry,
            1 => PersistOutcome::Removed,
            default => $this->unreadable($command),
        }, $this->perField(command: $command, value: $value, asked: $asked));
    }

    /**
     * What an `HTTL` of any form says of each field asked, in their order.
     *
     * @return list<Expiration>
     *
     * @throws UnexpectedReplyException
     */
    public function expirations(Command $command, mixed $value, int $asked): array
    {
        return array_map(
            static fn(int $reply): Expiration => Expiration::fromReply($reply),
            $this->perField(command: $command, value: $value, asked: $asked),
        );
    }

    /**
     * What a pop from one of several lists took, null when it took none:
     * the key, then one element (`BLPOP`) or a list of them (`LMPOP`).
     *
     * @throws UnexpectedReplyException
     */
    public function listPop(Command $command, mixed $value): ?ListPop
    {
        if ($value === null) {
            return null;
        }

        if (!is_array($value) || count($value) !== 2) {
            $this->unreadable($command);
        }

        $elements = is_array($value[1] ?? null) ? $this->texts($command, $value[1]) : [$this->text($command, $value[1] ?? null)];

        return $elements === [] ? $this->unreadable($command) : new ListPop(key: $this->text($command, $value[0] ?? null), elements: $elements);
    }

    /**
     * Each element as a string, none for a missing value: a pop with a
     * count from a missing list.
     *
     * @return list<string>
     *
     * @throws UnexpectedReplyException
     */
    public function textsOrNone(Command $command, mixed $value): array
    {
        return $value === null ? [] : $this->texts($command, $value);
    }

    /** @throws UnexpectedReplyException */
    public function nullableInteger(Command $command, mixed $value): ?int
    {
        return $value === null ? null : $this->integer($command, $value);
    }

    /**
     * Each element as an integer, in the server's order.
     *
     * @return list<int>
     *
     * @throws UnexpectedReplyException
     */
    public function integers(Command $command, mixed $value): array
    {
        if (!is_array($value)) {
            $this->unreadable($command);
        }

        return array_values(array_map(fn(mixed $element): int => $this->integer($command, $element), $value));
    }

    /**
     * Checks that the server queued a command sent after `MULTI`: any value
     * but `QUEUED` means that it ran it, outside a transaction.
     *
     * @throws UnexpectedReplyException
     */
    public function queued(Command $command, mixed $value): void
    {
        if ($value !== 'QUEUED') {
            $this->unreadable($command);
        }
    }

    /**
     * `EXEC`'s replies, one per queued command, or null when a watched key
     * changed and the server ran none.
     *
     * @return list<mixed>|null
     *
     * @throws UnexpectedReplyException
     */
    public function execReplies(Command $exec, mixed $value, int $queued): ?array
    {
        if ($value === null) {
            return null;
        }

        return is_array($value) && count($value) === $queued ? array_values($value) : $this->unreadable($exec);
    }

    /** @throws UnexpectedReplyException */
    public function integer(Command $command, mixed $value): int
    {
        return is_int($value) ? $value : $this->unreadable($command);
    }

    /**
     * A float: a RESP3 double, or a decimal string as RESP2 sends a
     * double, infinities included.
     *
     * @throws UnexpectedReplyException
     */
    public function number(Command $command, mixed $value): float
    {
        return match (true) {
            is_float($value) => $value,
            is_string($value) && is_numeric($value) => (float) $value,
            is_string($value) && isset(self::INFINITIES[strtolower($value)]) => self::INFINITIES[strtolower($value)],
            default => $this->unreadable($command),
        };
    }

    /**
     * A float or null: a missing score.
     *
     * @throws UnexpectedReplyException
     */
    public function nullableNumber(Command $command, mixed $value): ?float
    {
        return $value === null ? null : $this->number($command, $value);
    }

    /**
     * Each element as a float or null, in the server's order.
     *
     * @return list<?float>
     *
     * @throws UnexpectedReplyException
     */
    public function nullableNumbers(Command $command, mixed $value): array
    {
        if (!is_array($value)) {
            $this->unreadable($command);
        }

        return array_values(array_map(fn(mixed $element): ?float => $this->nullableNumber($command, $element), $value));
    }

    /**
     * Members with their scores: RESP3's list of pairs, or RESP2's flat
     * list of member and score, or one pair alone (`ZPOPMIN` without a
     * count); none for an empty list.
     *
     * @return list<ScoredMember>
     *
     * @throws UnexpectedReplyException
     */
    public function scoredMembers(Command $command, mixed $value): array
    {
        if (!is_array($value)) {
            $this->unreadable($command);
        }

        $elements = array_values($value);
        if (is_array($elements[0] ?? null)) {
            return array_map(fn(mixed $pair): ScoredMember => $this->scoredPair($command, $pair), $elements);
        }

        return $this->flatScored($command, $elements);
    }

    /**
     * A page of a `ZSCAN`: the next cursor, `0` at the end, and the
     * members found with their scores.
     *
     * @return array{string, list<ScoredMember>}
     *
     * @throws UnexpectedReplyException
     */
    public function scoredPage(Command $command, mixed $value): array
    {
        [$cursor, $flat] = $this->page($command, $value);

        return [$cursor, $this->flatScored($command, $flat)];
    }

    /**
     * What a pop from one of several sorted sets took, null when it took
     * none: the key, member and score (`BZPOPMIN`), or the key and a list
     * of members with scores (`ZMPOP`).
     *
     * @throws UnexpectedReplyException
     */
    public function sortedSetPop(Command $command, mixed $value): ?SortedSetPop
    {
        if ($value === null) {
            return null;
        }

        if (!is_array($value) || !in_array(needle: count($value), haystack: [2, 3], strict: true)) {
            $this->unreadable($command);
        }

        $elements = array_values($value);
        $members = count($elements) === 3
            ? [new ScoredMember(member: $this->text($command, $elements[1] ?? null), score: $this->number($command, $elements[2] ?? null))]
            : $this->scoredMembers($command, $elements[1] ?? null);

        return $members === [] ? $this->unreadable($command) : new SortedSetPop(key: $this->text($command, $elements[0] ?? null), members: $members);
    }

    /**
     * A yes or no: the integers 1 and 0, or a RESP3 boolean.
     *
     * @throws UnexpectedReplyException
     */
    public function flag(Command $command, mixed $value): bool
    {
        return match ($value) {
            1, true => true,
            0, false => false,
            default => $this->unreadable($command),
        };
    }

    /**
     * Each element as a yes or no, in the server's order.
     *
     * @return list<bool>
     *
     * @throws UnexpectedReplyException
     */
    public function flags(Command $command, mixed $value): array
    {
        if (!is_array($value)) {
            $this->unreadable($command);
        }

        return array_values(array_map(fn(mixed $element): bool => $this->flag($command, $element), $value));
    }

    /**
     * Whether a write happened: `OK`, or null when its condition was not
     * met (ADR-014).
     *
     * @throws UnexpectedReplyException
     */
    public function written(Command $command, mixed $value): bool
    {
        return match ($value) {
            'OK' => true,
            null => false,
            default => $this->unreadable($command),
        };
    }

    /**
     * `OK`, the reply of a command that always succeeds when it runs.
     *
     * @throws UnexpectedReplyException
     */
    public function ok(Command $command, mixed $value): void
    {
        if ($value !== 'OK') {
            $this->unreadable($command);
        }
    }

    /**
     * The address a Sentinel gives as a host and a port, both strings.
     *
     * @throws UnexpectedReplyException
     */
    private function address(Command $command, string $host, string $port): Endpoint
    {
        if (preg_match('/\A[1-9][0-9]{0,4}\z/', $port) !== 1 || !Endpoint::isTcpAddress($host, (int) $port)) {
            $this->unreadable($command);
        }

        return Endpoint::tcp($host, (int) $port);
    }

    /**
     * Names and values from a flat list of them, which holds an even
     * number of strings.
     *
     * @param list<string> $flat
     *
     * @throws UnexpectedReplyException
     */
    private function paired(Command $command, array $flat): HashFields
    {
        return count($flat) % 2 === 0 ? HashFields::fromPairs($flat) : $this->unreadable($command);
    }

    /**
     * One integer per field asked. An empty list means a missing key, as
     * Redis's schema of the field expiry commands describes, and reads as
     * -2 for each field.
     *
     * @return list<int>
     *
     * @throws UnexpectedReplyException
     */
    private function perField(Command $command, mixed $value, int $asked): array
    {
        if ($value === []) {
            return array_fill(start_index: 0, count: $asked, value: self::MISSING_FIELD);
        }

        if (!is_array($value) || count($value) !== $asked) {
            $this->unreadable($command);
        }

        return array_values(array_map(fn(mixed $code): int => $this->integer($command, $code), $value));
    }

    /**
     * A member and its score from a pair of them.
     *
     * @throws UnexpectedReplyException
     */
    private function scoredPair(Command $command, mixed $pair): ScoredMember
    {
        if (!is_array($pair) || count($pair) !== 2) {
            $this->unreadable($command);
        }

        $elements = array_values($pair);

        return new ScoredMember(member: $this->text($command, $elements[0] ?? null), score: $this->number($command, $elements[1] ?? null));
    }

    /**
     * Members with their scores from a flat list of member and score; a
     * member without its score is read as a missing score and refused.
     *
     * @param list<mixed> $flat
     *
     * @return list<ScoredMember>
     *
     * @throws UnexpectedReplyException
     */
    private function flatScored(Command $command, array $flat): array
    {
        return array_map(
            fn(array $pair): ScoredMember => new ScoredMember(member: $this->text($command, $pair[0] ?? null), score: $this->number($command, $pair[1] ?? null)),
            array_chunk($flat, 2),
        );
    }

    /** @throws UnexpectedReplyException */
    private function unreadable(Command $command): never
    {
        throw UnexpectedReplyException::ofAnotherShape(new Diagnostics(node: $this->node, phase: Phase::Read, execution: Execution::Executed, command: $command->name));
    }
}
