<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Contract\BeginSearch;
use KaririCode\Redis\Contract\FindKeys;
use KaririCode\Redis\Enum\KeyFlag;

/**
 * One rule for finding keys in a command's arguments, with the access the
 * command makes to them: the unit the key prefix, cluster routing and
 * replica eligibility are computed from (ADR-006).
 *
 * Preconditions: built from the official metadata through
 * `CommandCatalog`; `flags` holds exactly one access flag (`RO`, `RW`, `OW`
 * or `RM`).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\KeySpec;
 * use KaririCode\Redis\Core\Catalog\CommandCatalog;
 * use KaririCode\Redis\Enum\KeyFlag;
 *
 * $spec = new CommandCatalog()->find('GET')?->keySpecs[0];
 * assert($spec instanceof KeySpec && $spec->has(KeyFlag::ReadOnly));
 * assert(!$spec->isPartial() && $spec->positions(['GET', 'order']) === [1]);
 * ```
 *
 * References: redis.io "Command key specifications"; ADR-006; SPEC-001 §5.
 *
 * @api
 */
final readonly class KeySpec
{
    /** @param list<KeyFlag> $flags */
    public function __construct(
        public array $flags,
        public BeginSearch $beginSearch,
        public FindKeys $findKeys,
    ) {}

    public function has(KeyFlag $flag): bool
    {
        return in_array(needle: $flag, haystack: $this->flags, strict: true);
    }

    /**
     * True when the server may miss keys with this rule (`INCOMPLETE`) or
     * does not describe it (`unknown`): its keys are a lower bound.
     */
    public function isPartial(): bool
    {
        return $this->has(KeyFlag::Incomplete)
            || !$this->beginSearch->isKnown()
            || !$this->findKeys->isKnown();
    }

    /** True for an argument that counts for the slot and is not a key. */
    public function isNotKey(): bool
    {
        return $this->has(KeyFlag::NotKey);
    }

    /** True when the command only reads the key or its metadata. */
    public function isReadOnly(): bool
    {
        return $this->has(KeyFlag::ReadOnly);
    }

    /**
     * The argument indexes of the keys this rule finds: empty when its
     * keyword is absent, null when the rule is invalid for the call (an
     * unknown rule, a bad key count, a span past the arguments). The server
     * then drops every key the specifications found and asks the command's
     * own key function, or reports none.
     *
     * @param list<string> $argv
     * @return list<int>|null
     */
    public function positions(array $argv): ?array
    {
        if (!$this->beginSearch->isKnown() || !$this->findKeys->isKnown()) {
            return null;
        }

        $first = $this->beginSearch->start($argv);
        if ($first === null) {
            return [];
        }

        $bounds = $this->findKeys->bounds($argv, $first);
        if ($bounds === null || !$bounds->fits(count($argv))) {
            return null;
        }

        return $bounds->positions();
    }
}
