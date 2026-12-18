<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Routing;

use KaririCode\Redis\Core\Catalog\HashSlot;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\CommandSpec;
use KaririCode\Redis\ValueObject\KeyBounds;
use KaririCode\Redis\ValueObject\KeyNumKeys;

/**
 * Splits a command of the policy `multi_shard` (`MGET`, `MSET`, `DEL`,
 * `UNLINK`, `EXISTS`, `TOUCH`, `MSETEX`) into one command per slot of its
 * keys (ADR-011): each keeps the words before the first key, the count of
 * its keys where the command counts them, its keys with the words that go
 * with each (the value of `MSET`), and the words after the last key.
 *
 * Preconditions: the command is the one $spec describes, prefix applied.
 *
 * Thread-safety: immutable; safe to share.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Catalog\CommandCatalog;
 * use KaririCode\Redis\Core\Catalog\HashSlot;
 * use KaririCode\Redis\Core\Routing\KeySplit;
 * use KaririCode\Redis\ValueObject\Command;
 *
 * $mset = Command::of('MSET', '{a}1', 'x', '{b}1', 'y', '{a}2', 'z');
 * $parts = KeySplit::bySlot((new CommandCatalog())->find('MSET'), $mset);
 *
 * assert($parts[0][0] === HashSlot::of('a') && $parts[0][2] === [0, 2]);
 * assert($parts[0][1] == Command::of('MSET', '{a}1', 'x', '{a}2', 'z'));
 * assert($parts[1][1] == Command::of('MSET', '{b}1', 'y'));
 * ```
 *
 * References: ADR-011; SPEC-001 §8.4; redis.io "Command key specifications".
 *
 * @internal
 */
final readonly class KeySplit
{
    /**
     * The parts of the command, one per slot, in the order its keys first
     * name the slots: the slot, the command for it, and the places of its
     * keys among the command's keys. Null when the key specification gives
     * the command's keys no bounds.
     *
     * @return list<array{int, Command, non-empty-list<int>}>|null
     */
    public static function bySlot(CommandSpec $spec, Command $command): ?array
    {
        $words = $command->words();
        $found = self::bounds(spec: $spec, words: $words);
        if ($found === null) {
            return null;
        }

        [$bounds, $count] = $found;
        $positions = $bounds->positions();
        $head = array_slice(array: $words, offset: 1, length: $bounds->first - 1);
        $tail = array_slice(array: $words, offset: $bounds->last + $bounds->step);
        $bySlot = [];
        foreach ($positions as $place => $position) {
            $bySlot[HashSlot::of($words[$position])][] = $place;
        }

        $parts = [];
        foreach ($bySlot as $slot => $places) {
            $arguments = $count === null ? $head : array_replace($head, [$count - 1 => (string) count($places)]);
            foreach ($places as $place) {
                array_push($arguments, ...array_slice(array: $words, offset: $positions[$place], length: $bounds->step));
            }

            $parts[] = [$slot, Command::of($command->name, ...$arguments, ...$tail), $places];
        }

        return $parts;
    }

    /**
     * Where the command's keys are, by its first key specification, and
     * the place of the word that counts them, when one does.
     *
     * @param list<string> $words
     *
     * @return array{KeyBounds, int|null}|null
     */
    private static function bounds(CommandSpec $spec, array $words): ?array
    {
        $keys = $spec->keySpecs[0] ?? null;
        $first = $keys?->beginSearch->start($words);
        $bounds = $first === null ? null : $keys?->findKeys->bounds($words, $first);
        if ($keys === null || $first === null || $bounds === null || !$bounds->fits(count($words))) {
            return null;
        }

        return [$bounds, $keys->findKeys instanceof KeyNumKeys ? $first + $keys->findKeys->keyNumIndex : null];
    }
}
