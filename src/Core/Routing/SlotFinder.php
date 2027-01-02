<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Core\Catalog\HashSlot;
use KaririCode\Redis\Core\Catalog\KeyExtractor;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\Exception\KeysSpanSlotsException;
use KaririCode\Redis\Exception\KeysUnknownException;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\KeyPositions;

/**
 * The hash slot a command goes to in a cluster (SPEC-001 §5.4, §8.4): the
 * slot of its keys, found by the catalog's key specifications and the
 * arguments marked with `Key`, or none for a command without keys.
 *
 * Preconditions: the command is the one sent, any key prefix applied.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Catalog\HashSlot;
 * use KaririCode\Redis\Core\Routing\SlotFinder;
 * use KaririCode\Redis\Enum\ServerFamily;
 * use KaririCode\Redis\ValueObject\Command;
 *
 * $finder = new SlotFinder();
 * assert($finder->of(Command::of('MSET', '{cart}:a', '1', '{cart}:b', '2'), ServerFamily::Redis) === HashSlot::of('cart'));
 * assert($finder->of(Command::of('PING'), ServerFamily::Redis) === null);
 * ```
 *
 * References: ADR-006; ADR-011; SPEC-001 §5.3, §5.4, §8.4.
 *
 * @internal
 */
final readonly class SlotFinder
{
    public function __construct(
        private CommandCatalog $catalog = new CommandCatalog(),
        private KeyExtractor $extractor = new KeyExtractor(),
    ) {}

    /**
     * The slot of the command's keys; null for a command without keys.
     *
     * @throws KeysUnknownException when the catalog does not know the command and no argument is marked as a key
     * @throws KeysSpanSlotsException when its keys hash to different slots
     */
    public function of(Command $command, ServerFamily $family): ?int
    {
        $slots = $this->slots($command, $family);

        return match (count($slots)) {
            0 => null,
            1 => $slots[0],
            default => throw KeysSpanSlotsException::inOneCommand($command->name, $slots),
        };
    }

    /**
     * The slots of the command's keys, each once, in the order first met.
     *
     * @return list<int>
     *
     * @throws KeysUnknownException
     */
    public function slots(Command $command, ServerFamily $family): array
    {
        $words = $command->words();
        $marked = $command->markedKeys();
        $spec = $this->catalog->resolve(argv: $words, family: $family);
        if ($spec === null && $marked === []) {
            throw KeysUnknownException::inACluster($command->name);
        }

        $found = $spec === null ? KeyPositions::none() : $this->extractor->extract(spec: $spec, argv: $words);
        $positions = KeyPositions::of(keys: [...$found->keys, ...$marked], slotOnly: $found->slotOnly);

        return array_values(array_unique(array_map(HashSlot::of(...), $positions->slotWords($words))));
    }
}
