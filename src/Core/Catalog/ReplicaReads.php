<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Catalog;

use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\CommandSpec;

/**
 * Which commands a replica may answer (ADR-013): those the catalog knows
 * as reads, flagged `READONLY` with every key read-only, in every family
 * that has the command, since the family is unknown before the first
 * handshake. Everything else goes to the primary: a write, a command that
 * may write (`EVAL`, `PFCOUNT`), one that may wait (`XREAD`, `BLPOP`), and
 * one the catalog does not know.
 *
 * Two kinds of reads stay on the primary too. The scans, every command
 * whose name ends in `SCAN`: their cursor is a place in the hash table of
 * the node that gave it, which means nothing to another node. And those
 * about the memory of the node that runs them, `TOUCH`, `OBJECT FREQ` and
 * `OBJECT IDLETIME`: the primary's is the one that decides which keys are
 * evicted.
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless; the catalog keeps what it built.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Catalog\ReplicaReads;
 * use KaririCode\Redis\ValueObject\Command;
 *
 * $reads = new ReplicaReads();
 * assert($reads->allows(Command::of('GET', 'cart:42')) && $reads->allows(Command::of('EVAL_RO', 'return 1', 0)));
 * assert(!$reads->allows(Command::of('SET', 'cart:42', 'ana')) && !$reads->allows(Command::of('EVAL', 'return 1', 0)));
 * assert(!$reads->allows(Command::of('SCAN', '0')) && !$reads->allows(Command::of('JSON.GET', 'cart:42')));
 * ```
 *
 * References: ADR-006; ADR-013; SPEC-001 §5.1, §7.2, §7.3; redis.io
 * "SCAN", "Key eviction".
 *
 * @internal
 */
final readonly class ReplicaReads
{
    /** Reads of what the memory of one node remembers about a key, not of its value. */
    private const array ABOUT_THE_NODE = ['TOUCH', 'OBJECT FREQ', 'OBJECT IDLETIME'];

    public function __construct(
        private CommandCatalog $catalog = new CommandCatalog(),
    ) {}

    /** Whether a replica may answer $command. */
    public function allows(Command $command): bool
    {
        $words = $command->words();
        $isKnown = false;
        foreach (ServerFamily::cases() as $family) {
            $spec = $this->catalog->resolve($words, $family);
            if ($spec !== null && !self::isServedByAnyNode($spec)) {
                return false;
            }

            $isKnown = $isKnown || $spec !== null;
        }

        return $isKnown;
    }

    /** Whether the command only reads, at once, what every copy of the data holds. */
    private static function isServedByAnyNode(CommandSpec $spec): bool
    {
        return $spec->isReadOnly() && !$spec->isBlocking()
            && !str_ends_with($spec->name, 'SCAN') && !in_array(needle: $spec->name, haystack: self::ABOUT_THE_NODE, strict: true);
    }
}
