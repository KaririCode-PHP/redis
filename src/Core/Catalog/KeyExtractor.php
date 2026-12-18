<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Catalog;

use KaririCode\Redis\ValueObject\CommandSpec;
use KaririCode\Redis\ValueObject\KeyPositions;

/**
 * Finds the keys of a call the way the server does: from the command's key
 * specifications, or from a native extractor where the server marks them
 * incomplete or unknown, or their flags vary with the arguments
 * (`VARIABLE_FLAGS`: Valkey's `GEORADIUS` keeps only the last destination).
 * Routing, the key prefix and slot checks start here (ADR-006, ADR-011,
 * ADR-015).
 *
 * Preconditions: `$argv` holds the words as sent, the command name at 0 and
 * a subcommand at 1; `$spec` describes that command for the server family.
 * When a complete specification is invalid for the call (a bad key count, a
 * span past the arguments), the server drops every key and asks the
 * command's own key function, which reports none for such a call: so does
 * this extractor. `NOT_KEY` rules (the shard channel of `SPUBLISH`) only add
 * slot words and never drop keys, as `COMMAND GETKEYS` skips them.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Catalog\CommandCatalog;
 * use KaririCode\Redis\Core\Catalog\KeyExtractor;
 *
 * $catalog = new CommandCatalog();
 * $argv = ['MSET', 'a', '1', 'b', '2'];
 * $positions = (new KeyExtractor())->extract($catalog->resolve($argv), $argv);
 * assert($positions->names($argv) === ['a', 'b']);
 * assert($positions->isComplete);
 * ```
 *
 * References: redis.io "Command key specifications"; redis/redis
 * `src/db.c` (`getKeysFromCommandWithSpecs`, `getKeysUsingKeySpecs`);
 * ADR-006; SPEC-001 §5.3.
 *
 * @api
 */
final readonly class KeyExtractor
{
    public function __construct(
        private NativeKeyExtractor $native = new NativeKeyExtractor(),
    ) {}

    /** @param list<string> $argv */
    public function extract(CommandSpec $spec, array $argv): KeyPositions
    {
        $complete = $spec->hasCompleteKeySpecs();
        $native = $spec->findsKeysNatively() ? $this->native->extract($spec->name, $argv) : null;
        if ($native !== null) {
            return $native;
        }

        $keys = [];
        $slotOnly = [];
        foreach ($spec->keySpecs as $keySpec) {
            $positions = $keySpec->positions($argv);
            if ($keySpec->isNotKey()) {
                $slotOnly[] = $positions ?? [];
                continue;
            }
            if ($positions === null && $complete) {
                return KeyPositions::none();
            }
            $keys[] = $positions ?? [];
        }

        return KeyPositions::of(keys: array_merge(...$keys), slotOnly: array_merge(...$slotOnly), isComplete: $complete);
    }
}
