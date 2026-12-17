<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Catalog;

use KaririCode\Redis\Core\Catalog\Generated\CommandTable;
use KaririCode\Redis\Enum\CommandFlag;
use KaririCode\Redis\Enum\KeyFlag;
use KaririCode\Redis\Enum\RequestPolicy;
use KaririCode\Redis\Enum\ResponsePolicy;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\CommandSpec;
use KaririCode\Redis\ValueObject\IndexSearch;
use KaririCode\Redis\ValueObject\KeyNumKeys;
use KaririCode\Redis\ValueObject\KeySpec;
use KaririCode\Redis\ValueObject\KeywordSearch;
use KaririCode\Redis\ValueObject\RangeKeys;
use KaririCode\Redis\ValueObject\UnknownKeys;
use KaririCode\Redis\ValueObject\UnknownSearch;

/**
 * The commands of Redis and Valkey as their official metadata describes
 * them, looked up by name and by the arguments of a call; the generated
 * table is the source and a `COMMAND INFO` reply can add what it lacks
 * (ADR-006).
 *
 * Preconditions: names are matched case-insensitively; a subcommand is
 * found either as `CLIENT SETINFO` or as the arguments `['CLIENT',
 * 'SETINFO', ...]`.
 *
 * Thread-safety: specifications are built on first use and kept for the
 * life of the catalog; building is deterministic, so concurrent use can at
 * worst build one twice. The catalog holds no request data.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Catalog\CommandCatalog;
 * use KaririCode\Redis\Enum\ServerFamily;
 *
 * $catalog = new CommandCatalog();
 * assert($catalog->find('GET')?->isReadOnly() === true);
 * assert($catalog->resolve(['CLIENT', 'SETINFO', 'LIB-NAME', 'x'])?->name === 'CLIENT SETINFO');
 * assert($catalog->find('DELIFEQ', ServerFamily::Redis) === null);
 * assert($catalog->find('DELIFEQ', ServerFamily::Valkey) !== null);
 * ```
 *
 * References: ADR-001; ADR-006; SPEC-001 §5.
 *
 * @api
 */
final class CommandCatalog
{
    private const string REQUEST_POLICY = 'request_policy:';
    private const string RESPONSE_POLICY = 'response_policy:';

    /** @var array<string, array<string, CommandSpec>> */
    private array $built = [];

    /** The specification of a command or subcommand, by its full name. */
    public function find(string $name, ServerFamily $family = ServerFamily::Redis): ?CommandSpec
    {
        $name = strtoupper($name);
        if (isset($this->built[$family->value][$name])) {
            return $this->built[$family->value][$name];
        }
        if (!isset(CommandTable::ARITY[$family->value][$name])) {
            return null;
        }

        return $this->built[$family->value][$name] = self::build($name, $family);
    }

    /**
     * The specification for the words of a call: a container's subcommand
     * when the container has it, else the command itself.
     *
     * @param list<string> $argv the command name first, then its arguments
     */
    public function resolve(array $argv, ServerFamily $family = ServerFamily::Redis): ?CommandSpec
    {
        if ($argv === []) {
            return null;
        }

        $command = $this->find($argv[0], $family);
        if ($command === null || !$command->isContainer || !isset($argv[1])) {
            return $command;
        }

        return $this->find($argv[0] . ' ' . $argv[1], $family) ?? $command;
    }

    /**
     * Every command and subcommand name of a family, sorted.
     *
     * @return list<string>
     */
    public function names(ServerFamily $family): array
    {
        return array_keys(CommandTable::ARITY[$family->value]);
    }

    private static function build(string $name, ServerFamily $family): CommandSpec
    {
        $table = $family->value;
        $tips = CommandTable::TIPS[$table][$name] ?? [];
        $request = self::tip($tips, self::REQUEST_POLICY);
        $response = self::tip($tips, self::RESPONSE_POLICY);

        return new CommandSpec(
            name: $name,
            family: $family,
            arity: CommandTable::ARITY[$table][$name],
            flags: array_map(
                static fn(string $flag): CommandFlag => CommandFlag::from($flag),
                CommandTable::FLAGS[$table][$name],
            ),
            keySpecs: array_map(self::keySpec(...), CommandTable::KEYS[$table][$name] ?? []),
            requestPolicy: $request === null ? null : RequestPolicy::from($request),
            responsePolicy: $response === null ? null : ResponsePolicy::from($response),
            nondeterministicOutput: in_array(needle: 'nondeterministic_output', haystack: $tips, strict: true),
            nondeterministicOutputOrder: in_array(
                needle: 'nondeterministic_output_order',
                haystack: $tips,
                strict: true,
            ),
            since: CommandTable::SINCE[$table][$name],
            group: CommandTable::GROUP[$table][$name],
            isContainer: in_array(needle: $name, haystack: CommandTable::CONTAINERS[$table], strict: true),
            deprecatedSince: CommandTable::DEPRECATED[$table][$name] ?? null,
        );
    }

    /** @param array{list<string>, list<int|string>, list<int|string>} $raw the flags, the begin search and the find rule */
    private static function keySpec(array $raw): KeySpec
    {
        [$flags, $begin, $find] = $raw;

        $beginSearch = match ($begin[0]) {
            'index' => new IndexSearch((int) $begin[1]),
            'keyword' => new KeywordSearch((string) $begin[1], (int) $begin[2]),
            default => new UnknownSearch(),
        };
        $findKeys = match ($find[0]) {
            'range' => new RangeKeys(lastKey: (int) $find[1], step: (int) $find[2], limit: (int) $find[3]),
            'keynum' => new KeyNumKeys(keyNumIndex: (int) $find[1], firstKey: (int) $find[2], step: (int) $find[3]),
            default => new UnknownKeys(),
        };

        return new KeySpec(
            flags: array_map(static fn(string $flag): KeyFlag => KeyFlag::from($flag), $flags),
            beginSearch: $beginSearch,
            findKeys: $findKeys,
        );
    }

    /**
     * The value of the tip with the prefix, such as `all_shards` for
     * `request_policy:all_shards`, or null when the command has none.
     *
     * @param list<string> $tips
     */
    private static function tip(array $tips, string $prefix): ?string
    {
        /** @var string|null $tip Psalm 6.19 types array_find() as mixed; PHPStan infers this type */
        $tip = array_find($tips, static fn(string $tip): bool => str_starts_with($tip, $prefix));

        return $tip === null ? null : substr($tip, strlen($prefix));
    }
}
