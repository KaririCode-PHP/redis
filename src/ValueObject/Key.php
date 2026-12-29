<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

/**
 * Marks an argument as a key when the server cannot say so: a module
 * command that `COMMAND INFO` does not describe, or a server where
 * `COMMAND` is renamed. Marked keys take the prefix and decide the cluster
 * slot; for every command the catalog knows, keys are found without marks
 * (ADR-006, ADR-015).
 *
 * Preconditions: any byte string, the empty string included, as Redis
 * allows.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Key;
 * use KaririCode\Redis\ValueObject\Command;
 *
 * $command = Command::of('MYMODULE.GET', Key::of('doc:1'));
 * assert($command->words() === ['MYMODULE.GET', 'doc:1']);
 * assert($command->markedKeys() === [1]);
 * ```
 *
 * References: ADR-006; ADR-015; SPEC-001 §5.3.
 *
 * @api
 */
final readonly class Key
{
    private function __construct(public string $name) {}

    public static function of(string $name): self
    {
        return new self($name);
    }
}
