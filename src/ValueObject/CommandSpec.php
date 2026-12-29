<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Enum\CommandFlag;
use KaririCode\Redis\Enum\KeyFlag;
use KaririCode\Redis\Enum\RequestPolicy;
use KaririCode\Redis\Enum\ResponsePolicy;
use KaririCode\Redis\Enum\ServerFamily;

/**
 * What one server family says about one command: arity, flags, key
 * specifications, cluster tips and history. Routing, the key prefix,
 * replica reads, blocking deadlines and retries are decided from it
 * (ADR-006, ADR-009, ADR-011, ADR-012, ADR-013).
 *
 * Preconditions: built by `CommandCatalog` from the generated table or from
 * a `COMMAND INFO` reply; `name` is upper case, a subcommand after its
 * container and one space (`CLIENT SETINFO`).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\CommandSpec;
 * use KaririCode\Redis\Core\Catalog\CommandCatalog;
 *
 * $catalog = new CommandCatalog();
 * $get = $catalog->find('GET');
 * assert($get instanceof CommandSpec && $get->isReadOnly() && !$get->isBlocking());
 * assert($catalog->find('SET')?->isReadOnly() === false);
 * ```
 *
 * References: redis.io "COMMAND", "Command key specifications", "Command
 * tips"; ADR-006; SPEC-001 §5.1.
 *
 * @api
 */
final readonly class CommandSpec
{
    /**
     * @param list<CommandFlag> $flags
     * @param list<KeySpec> $keySpecs
     */
    public function __construct(
        public string $name,
        public ServerFamily $family,
        public int $arity,
        public array $flags,
        public array $keySpecs,
        public ?RequestPolicy $requestPolicy,
        public ?ResponsePolicy $responsePolicy,
        public bool $nondeterministicOutput,
        public bool $nondeterministicOutputOrder,
        public string $since,
        public string $group,
        public bool $isContainer,
        public ?string $deprecatedSince,
    ) {}

    public function has(CommandFlag $flag): bool
    {
        return in_array(needle: $flag, haystack: $this->flags, strict: true);
    }

    /**
     * True when the command may run on a replica: flagged `READONLY` and
     * every key specification read-only (ADR-012, ADR-013).
     */
    public function isReadOnly(): bool
    {
        return $this->has(CommandFlag::ReadOnly)
            && array_all($this->keySpecs, static fn(KeySpec $keySpec): bool => $keySpec->isReadOnly());
    }

    /** True for a command that may wait on the server (ADR-009). */
    public function isBlocking(): bool
    {
        return $this->has(CommandFlag::Blocking);
    }

    /** True when every key specification is fully described by the server. */
    public function hasCompleteKeySpecs(): bool
    {
        return !array_any($this->keySpecs, static fn(KeySpec $keySpec): bool => $keySpec->isPartial());
    }

    /**
     * True when the server finds the keys with the command's own function
     * instead of its key specifications: one of them is partial, or its
     * flags vary with the arguments (`VARIABLE_FLAGS`), as
     * `getKeysFromCommandWithSpecs()` decides.
     */
    public function findsKeysNatively(): bool
    {
        return array_any(
            $this->keySpecs,
            static fn(KeySpec $keySpec): bool => $keySpec->isPartial() || $keySpec->has(KeyFlag::VariableFlags),
        );
    }

    /** True when the server accepts the given number of words (name included). */
    public function acceptsArgumentCount(int $words): bool
    {
        return $this->arity >= 0 ? $words === $this->arity : $words >= -$this->arity;
    }
}
