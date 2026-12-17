<?php

declare(strict_types=1);

/*
 * Generates src/Core/Catalog/Generated/CommandTable.php from the command
 * metadata of the official servers (ADR-006). It reads src/commands/*.json of
 * a local checkout of redis/redis and of valkey-io/valkey at their pinned tags
 * (tools/catalog/fetch.sh) and keeps only functional facts: names, arity,
 * flags, key specifications, command tips, first version, group and
 * deprecation. Summaries, documentation text, arguments and reply schemas are
 * never copied (ADR-006, "Licensing of the inputs").
 *
 * Usage:
 *   php tools/catalog/generate.php <redis-checkout> <valkey-checkout> [--check]
 *
 * --check writes nothing: it exits 0 when the committed file matches, 1 when it
 * differs, 2 when an input is missing (Spec §26, exit status).
 */

const OUTPUT = __DIR__ . '/../../src/Core/Catalog/Generated/CommandTable.php';

/** @return array{tag: string, commit: string, files: array<string, string>} */
function readSource(string $checkout): array
{
    $directory = $checkout . '/src/commands';
    if (!is_dir($directory)) {
        fwrite(STDERR, "No src/commands directory under {$checkout}\n");
        exit(2);
    }

    $files = glob($directory . '/*.json') ?: [];
    sort($files);
    $contents = [];
    foreach ($files as $file) {
        $contents[basename($file)] = (string) file_get_contents($file);
    }

    return [
        'tag' => trim((string) shell_exec('git -C ' . escapeshellarg($checkout) . ' describe --tags 2>/dev/null')),
        'commit' => trim((string) shell_exec('git -C ' . escapeshellarg($checkout) . ' rev-parse HEAD 2>/dev/null')),
        'files' => $contents,
    ];
}

/**
 * @param array<string, string> $files
 * @return array<string, array<string, mixed>>
 */
function buildTable(array $files): array
{
    $entries = [];
    $containers = [];
    foreach ($files as $json) {
        /** @var array<string, array<string, mixed>> $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        foreach ($decoded as $name => $command) {
            $container = isset($command['container']) ? (string) $command['container'] : null;
            $fullName = strtoupper($container === null ? $name : $container . ' ' . $name);
            if ($container !== null) {
                $containers[strtoupper($container)] = true;
            }
            $entries[$fullName] = entry($command);
        }
    }

    foreach (array_keys($containers) as $container) {
        if (isset($entries[$container])) {
            $entries[$container]['container'] = true;
        }
    }

    ksort($entries, SORT_STRING);

    return $entries;
}

/**
 * @param array<string, mixed> $command
 * @return array<string, mixed>
 */
function entry(array $command): array
{
    $entry = [
        'arity' => (int) $command['arity'],
        'flags' => array_values(array_map('strval', $command['command_flags'] ?? [])),
        'keys' => array_map('keySpec', $command['key_specs'] ?? []),
        'tips' => array_values(array_map('strtolower', $command['command_tips'] ?? [])),
        'since' => (string) ($command['since'] ?? ''),
        'group' => (string) ($command['group'] ?? ''),
    ];
    if (isset($command['deprecated_since'])) {
        $entry['deprecated'] = (string) $command['deprecated_since'];
    }

    return $entry;
}

/**
 * @param array<string, mixed> $spec
 * @return array{0: list<string>, 1: list<int|string>, 2: list<int|string>}
 */
function keySpec(array $spec): array
{
    /** @var array<string, mixed> $begin */
    $begin = $spec['begin_search'];
    /** @var array<string, mixed> $find */
    $find = $spec['find_keys'];

    $beginSearch = match (true) {
        isset($begin['index']) => ['index', (int) $begin['index']['pos']],
        isset($begin['keyword']) => [
            'keyword',
            (string) $begin['keyword']['keyword'],
            (int) $begin['keyword']['startfrom'],
        ],
        default => ['unknown'],
    };
    $findKeys = match (true) {
        isset($find['range']) => [
            'range',
            (int) $find['range']['lastkey'],
            (int) $find['range']['step'],
            (int) $find['range']['limit'],
        ],
        isset($find['keynum']) => [
            'keynum',
            (int) $find['keynum']['keynumidx'],
            (int) $find['keynum']['firstkey'],
            (int) $find['keynum']['step'],
        ],
        default => ['unknown'],
    };

    return [array_values(array_map('strval', $spec['flags'] ?? [])), $beginSearch, $findKeys];
}

/** @param array<string, string> $files */
function digest(array $files): string
{
    $lines = [];
    foreach ($files as $name => $contents) {
        $lines[] = $name . ' ' . hash('sha256', $contents);
    }

    return hash('sha256', implode("\n", $lines));
}

function export(mixed $value, int $depth = 2): string
{
    if (!is_array($value)) {
        return var_export($value, true);
    }
    if ($value === []) {
        return '[]';
    }
    $isList = array_is_list($value);
    $scalarList = $isList && array_filter($value, 'is_array') === [];
    if ($scalarList) {
        return '[' . implode(', ', array_map(static fn(mixed $item): string => export($item), $value)) . ']';
    }

    $pad = str_repeat('    ', $depth);
    $lines = [];
    foreach ($value as $key => $item) {
        $prefix = $isList ? '' : var_export($key, true) . ' => ';
        $lines[] = $pad . $prefix . export($item, $depth + 1) . ',';
    }

    return "[\n" . implode("\n", $lines) . "\n" . str_repeat('    ', $depth - 1) . ']';
}

/**
 * The facts of every command, one table per fact, as the generated class
 * keeps them.
 *
 * @param array<string, array<string, mixed>> $table
 * @return array<string, array<mixed>>
 */
function fields(array $table): array
{
    $fields = ['ARITY' => [], 'FLAGS' => [], 'KEYS' => [], 'TIPS' => [], 'SINCE' => [], 'GROUP' => [], 'CONTAINERS' => [], 'DEPRECATED' => []];
    foreach ($table as $name => $entry) {
        $fields['ARITY'][$name] = $entry['arity'];
        $fields['FLAGS'][$name] = $entry['flags'];
        if ($entry['keys'] !== []) {
            $fields['KEYS'][$name] = $entry['keys'];
        }
        if ($entry['tips'] !== []) {
            $fields['TIPS'][$name] = $entry['tips'];
        }
        $fields['SINCE'][$name] = $entry['since'];
        $fields['GROUP'][$name] = $entry['group'];
        if (($entry['container'] ?? false) === true) {
            $fields['CONTAINERS'][] = $name;
        }
        if (isset($entry['deprecated'])) {
            $fields['DEPRECATED'][$name] = $entry['deprecated'];
        }
    }

    return $fields;
}

/**
 * The constants of the generated class: one per fact, each keyed by family
 * (`redis`, `valkey`) and then by command name, with the type PHPStan and
 * Psalm read.
 *
 * @param array<string, array<mixed>> $redis
 * @param array<string, array<mixed>> $valkey
 */
function constants(array $redis, array $valkey): string
{
    $facts = [
        'ARITY' => ['array<string, int>', 'The arity of each command: its exact number of words, or minus the least.'],
        'FLAGS' => ['array<string, list<string>>', 'The command flags of each command, as `command_flags` spells them.'],
        'KEYS' => ['array<string, list<array{list<string>, list<int|string>, list<int|string>}>>', 'The key specifications of the commands with keys: flags, begin search, find keys.'],
        'TIPS' => ['array<string, list<string>>', 'The command tips, in lower case, of the commands that have them.'],
        'SINCE' => ['array<string, string>', 'The version that added each command.'],
        'GROUP' => ['array<string, string>', 'The group of each command.'],
        'CONTAINERS' => ['list<string>', 'The commands that hold subcommands.'],
        'DEPRECATED' => ['array<string, string>', 'The version that deprecated each deprecated command.'],
    ];
    $constants = [];
    foreach ($facts as $fact => [$type, $summary]) {
        $value = export(['redis' => $redis[$fact], 'valkey' => $valkey[$fact]], 2);
        $constants[] = "    /**\n     * {$summary}\n     *\n     * @var array{redis: {$type}, valkey: {$type}}\n     */\n    public const array {$fact} = {$value};";
    }

    return implode("\n\n", $constants);
}

/**
 * @param array{tag: string, commit: string, files: array<string, string>} $redis
 * @param array{tag: string, commit: string, files: array<string, string>} $valkey
 */
function render(array $redis, array $valkey): string
{
    $constants = constants(fields(buildTable($redis['files'])), fields(buildTable($valkey['files'])));
    $redisDigest = digest($redis['files']);
    $valkeyDigest = digest($valkey['files']);

    return <<<PHP
        <?php

        declare(strict_types=1);

        // Generated by tools/catalog/generate.php from the official command metadata
        // (ADR-006). Do not edit: regenerate with `composer catalog`.

        namespace KaririCode\\Redis\\Core\\Catalog\\Generated;

        /**
         * The commands of Redis {$redis['tag']} and Valkey {$valkey['tag']}, as functional
         * facts read from their src/commands/*.json: arity, flags, key specifications,
         * command tips, first version, group and deprecation, one table per fact, keyed
         * by family (`redis`, `valkey`) and by command name.
         *
         * Preconditions: none; the tables are constants.
         *
         * Thread-safety: immutable.
         *
         * Side effects: none.
         *
         * Example: `CommandTable::ARITY['redis']['GET'] === 2`.
         *
         * References: ADR-001; ADR-006; SPEC-001 §5.
         *
         * @internal
         */
        final class CommandTable
        {
            public const string REDIS_TAG = '{$redis['tag']}';
            public const string REDIS_COMMIT = '{$redis['commit']}';
            public const string REDIS_SOURCES_SHA256 = '{$redisDigest}';
            public const string VALKEY_TAG = '{$valkey['tag']}';
            public const string VALKEY_COMMIT = '{$valkey['commit']}';
            public const string VALKEY_SOURCES_SHA256 = '{$valkeyDigest}';

        {$constants}
        }

        PHP;
}

$arguments = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => $a !== '--check'));
$check = in_array('--check', $argv, true);
if (count($arguments) !== 2) {
    fwrite(STDERR, "Usage: php tools/catalog/generate.php <redis-checkout> <valkey-checkout> [--check]\n");
    exit(2);
}

$code = render(readSource($arguments[0]), readSource($arguments[1]));

if ($check) {
    $current = is_file(OUTPUT) ? (string) file_get_contents(OUTPUT) : '';
    if ($current === $code) {
        fwrite(STDOUT, "The committed catalog matches its sources.\n");
        exit(0);
    }
    fwrite(STDOUT, "The committed catalog differs from its sources: run composer catalog.\n");
    exit(1);
}

if (!is_dir(dirname(OUTPUT))) {
    mkdir(dirname(OUTPUT), 0o755, true);
}
file_put_contents(OUTPUT, $code);
fwrite(STDOUT, 'Wrote ' . realpath(OUTPUT) . "\n");
