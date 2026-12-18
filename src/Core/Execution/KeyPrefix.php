<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Execution;

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\KeyExtractor;
use KaririCode\Redis\Enum\Execution;
use KaririCode\Redis\Enum\Phase;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\CommandNotAllowedException;
use KaririCode\Redis\Exception\KeysUnknownException;
use KaririCode\Redis\Exception\UnexpectedReplyException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Diagnostics;
use KaririCode\Redis\ValueObject\KeyPositions;
use KaririCode\Redis\ValueObject\Reply\Map;

/**
 * The key prefix of ADR-015 (SPEC-001 §13.6): every key a command names
 * gets the prefix, wherever the key specifications put it (ADR-006), script
 * `KEYS` and the patterns of `SORT` included, and every key a reply names
 * loses it. Keys are found by the catalog of the server's family, by the
 * native extractors where the specifications are incomplete, and by the
 * arguments marked with `Key`, which a command the catalog does not know
 * needs (RD_4704). `SCAN` lists only the prefix's keys: its `MATCH`
 * pattern, given or not, starts with the prefix, whose glob characters are
 * escaped. `FLUSHDB`, `FLUSHALL`, `DBSIZE`, `KEYS` and `RANDOMKEY` reach
 * beyond any prefix and are refused (RD_4762). Channels are not keys, and a
 * sharded channel only counts for the slot: neither takes the prefix.
 *
 * Preconditions: the prefix passed `ClientConfig`'s checks (1 to 256 bytes,
 * no whitespace or control character).
 *
 * Thread-safety: immutable apart from the catalog's cache; one per client.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Execution\KeyPrefix;
 * use KaririCode\Redis\Enum\ServerFamily;
 * use KaririCode\Redis\ValueObject\Command;
 *
 * $prefix = new KeyPrefix('app:');
 * $sent = $prefix->apply(Command::of('EVAL', 'return 1', 2, 'a', 'b', 'arg'), ServerFamily::Redis);
 * assert($sent->words() === ['EVAL', 'return 1', '2', 'app:a', 'app:b', 'arg']);
 * assert($prefix->strip(Command::of('BLPOP', 'jobs', 1), ['app:jobs', 'job-7'], '127.0.0.1:6379') === ['jobs', 'job-7']);
 * ```
 *
 * References: ADR-006; ADR-015; SPEC-001 §5.3, §13.6; redis.io "SCAN"
 * (MATCH, glob-style patterns), "SORT" (BY and GET patterns).
 *
 * @internal
 */
final readonly class KeyPrefix
{
    /** Commands that reach every key of the database, beyond any prefix. */
    private const array BEYOND = ['FLUSHDB', 'FLUSHALL', 'DBSIZE', 'KEYS', 'RANDOMKEY'];

    /** The glob characters of a `MATCH` pattern, which the prefix must not carry unescaped. */
    private const string GLOB = '*?[]\\';

    /**
     * Where a reply names keys: first in an array (the pops), in the list at
     * index 1 (`SCAN`'s page), or as each stream's name (`XREAD`).
     */
    private const array REPLY_KEYS = [
        'BLPOP' => 'first', 'BRPOP' => 'first', 'BZPOPMIN' => 'first', 'BZPOPMAX' => 'first',
        'LMPOP' => 'first', 'BLMPOP' => 'first', 'ZMPOP' => 'first', 'BZMPOP' => 'first',
        'SCAN' => 'page',
        'XREAD' => 'streams', 'XREADGROUP' => 'streams',
    ];

    public function __construct(
        private string $prefix,
        private CommandCatalog $catalog = new CommandCatalog(),
        private KeyExtractor $extractor = new KeyExtractor(),
    ) {}

    /**
     * The command with the prefix on every key it names.
     *
     * @throws CommandNotAllowedException when the command reaches beyond any prefix
     * @throws KeysUnknownException when the catalog does not know the command and no argument is marked as a key
     */
    public function apply(Command $command, ServerFamily $family): Command
    {
        if (in_array(needle: $command->name, haystack: self::BEYOND, strict: true)) {
            throw CommandNotAllowedException::reachesBeyondThePrefix($command->name);
        }

        $words = $command->words();
        if ($command->name === 'SCAN') {
            return Command::of('SCAN', ...$this->matched(array_slice(array: $words, offset: 1)));
        }

        $positions = $this->positions(command: $command, words: $words, family: $family);
        foreach ([...$positions->keys, ...$positions->patterns] as $index) {
            $words[$index] = $this->prefix . $words[$index];
        }

        return Command::of($command->name, ...array_slice(array: $words, offset: 1));
    }

    /**
     * The reply with the prefix taken off every key it names.
     *
     * @param string $node the node that replied, for the diagnostics of a key outside the prefix
     *
     * @throws UnexpectedReplyException when a key in the reply lacks the prefix
     */
    public function strip(Command $command, mixed $reply, string $node): mixed
    {
        if (!is_array($reply) && !$reply instanceof Map) {
            return $reply;
        }

        return match (self::REPLY_KEYS[$command->name] ?? null) {
            'first' => is_array($reply) && $reply !== [] ? [$this->bare(key: $reply[0], command: $command, node: $node), ...array_slice(array: $reply, offset: 1)] : $reply,
            'page' => is_array($reply) ? $this->page(reply: $reply, command: $command, node: $node) : $reply,
            'streams' => $this->streams(reply: $reply, command: $command, node: $node),
            default => $reply,
        };
    }

    /**
     * Where the command's keys are: the catalog's and the marked ones.
     *
     * @param list<string> $words
     *
     * @throws KeysUnknownException
     */
    private function positions(Command $command, array $words, ServerFamily $family): KeyPositions
    {
        $marked = $command->markedKeys();
        $spec = $this->catalog->resolve(argv: $words, family: $family);
        if ($spec === null && $marked === []) {
            throw KeysUnknownException::withoutMarks($command->name);
        }

        $found = $spec === null ? KeyPositions::none() : $this->extractor->extract(spec: $spec, argv: $words);

        return KeyPositions::of(keys: [...$found->keys, ...$marked], patterns: $found->patterns);
    }

    /**
     * `SCAN`'s options with a `MATCH` pattern that starts with the escaped
     * prefix: the one given, or `*` when none is.
     *
     * @param list<string> $arguments the cursor, then the options
     *
     * @return list<string>
     */
    private function matched(array $arguments): array
    {
        $escaped = addcslashes(string: $this->prefix, characters: self::GLOB);
        for ($index = 1; $index + 1 < count($arguments); $index += 2) {
            if (strcasecmp($arguments[$index], 'MATCH') === 0) {
                return [...array_slice(array: $arguments, offset: 0, length: $index + 1), $escaped . $arguments[$index + 1], ...array_slice(array: $arguments, offset: $index + 2)];
            }
        }

        return [...$arguments, 'MATCH', $escaped . '*'];
    }

    /**
     * `XREAD`'s reply without the prefix on each stream's name: a map in
     * RESP3, a list of name and entries in RESP2.
     *
     * @param array<array-key, mixed>|Map $reply
     *
     * @return array<array-key, mixed>|Map
     */
    private function streams(array|Map $reply, Command $command, string $node): array|Map
    {
        if ($reply instanceof Map) {
            $pairs = array_map(
                fn(mixed $key, mixed $value): array => [$this->bare(key: $key, command: $command, node: $node), $value],
                $reply->keys(),
                $reply->values(),
            );

            return Map::fromPairs(array_merge(...$pairs));
        }

        return array_map(
            fn(mixed $stream): mixed => is_array($stream) && $stream !== [] ? [$this->bare(key: $stream[0], command: $command, node: $node), ...array_slice(array: $stream, offset: 1)] : $stream,
            $reply,
        );
    }

    /**
     * `SCAN`'s page, the cursor and the keys, without the prefix on the keys.
     *
     * @param array<array-key, mixed> $reply
     *
     * @return array<array-key, mixed>
     */
    private function page(array $reply, Command $command, string $node): array
    {
        $keys = $reply[1] ?? null;
        if (!is_array($keys)) {
            return $reply;
        }

        return [$reply[0] ?? null, array_map(fn(mixed $key): mixed => $this->bare(key: $key, command: $command, node: $node), $keys)];
    }

    /**
     * $key without the prefix; a key that lacks it names a key the client
     * never asked about.
     *
     * @throws UnexpectedReplyException
     */
    private function bare(mixed $key, Command $command, string $node): mixed
    {
        if (!is_string($key)) {
            return $key;
        }

        if (!str_starts_with($key, $this->prefix)) {
            throw UnexpectedReplyException::keyOutsideThePrefix(new Diagnostics(node: $node, phase: Phase::Read, execution: Execution::Executed, command: $command->name));
        }

        return substr($key, strlen($this->prefix));
    }
}
