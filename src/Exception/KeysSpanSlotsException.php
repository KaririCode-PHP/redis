<?php

declare(strict_types=1);

namespace KaririCode\Redis\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationFailure;

/**
 * RD_4703: the keys of a call that runs on one node hash to different
 * slots of the cluster (SPEC-001 §8.4): a transaction, a script, or a
 * command that is not split by slot. The client refuses it before sending
 * it, where the server would answer `CROSSSLOT`.
 *
 * Only a change of the keys fixes it, such as one hash tag for all of
 * them: the Configuration family (ADR-027). The message names neither the
 * keys nor their slots (E-047); `$slots` holds the slots.
 *
 * Preconditions: built only through the named constructors, at the line
 * that found the slots.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Exception\KeysSpanSlotsException;
 * use KaririCode\Redis\Exception\RedisCode;
 *
 * // A transaction with the keys "a" and "b": give them one hash tag, such as {cart:42}.
 * $error = KeysSpanSlotsException::inATransaction([15495, 3300]);
 * assert($error->errorCode === RedisCode::KeysSpanSlots);
 * assert($error->slots === [15495, 3300]);
 * ```
 *
 * References: ADR-011; ADR-027; SPEC-001 §8.3, §8.4, §9.1; redis.io "Redis
 * cluster specification", hash tags.
 *
 * @api
 */
final class KeysSpanSlotsException extends ConfigurationFailure implements RedisException
{
    /** @param list<int> $slots the slots the keys hash to, in the order first met */
    private function __construct(
        string $rule,
        public readonly array $slots,
    ) {
        parent::__construct(errorCode: RedisCode::KeysSpanSlots, message: $rule);
    }

    /** @param list<int> $slots */
    public static function inOneCommand(string $command, array $slots): self
    {
        return new self(self::quote($command) . ' was not sent: its keys hash to different slots of the cluster; give them one hash tag, such as {cart:42}.', $slots);
    }

    /** @param list<int> $slots */
    public static function inATransaction(array $slots): self
    {
        return new self('The transaction was not sent: its keys hash to different slots of the cluster; give them one hash tag, such as {cart:42}.', $slots);
    }
}
