<?php

declare(strict_types=1);

namespace KaririCode\Redis\Contract;

/**
 * Where the keys of one key specification begin in a command's arguments:
 * at a fixed index, after a keyword, or at a position the server does not
 * describe (`unknown`).
 *
 * Preconditions: `$argv` holds the command name at index 0, then its
 * subcommand when it has one, then the arguments, all as sent.
 *
 * Thread-safety: implementations are immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Contract\BeginSearch;
 * use KaririCode\Redis\ValueObject\IndexSearch;
 *
 * $search = new IndexSearch(1);
 * assert($search instanceof BeginSearch && $search->start(['GET', 'k']) === 1);
 * assert($search->start(['GET']) === null);
 * ```
 *
 * References: redis.io "Command key specifications" (begin_search); ADR-006.
 *
 * @api
 */
interface BeginSearch
{
    /**
     * The index of the first key, or null when this specification yields no
     * key for these arguments (keyword absent, or an unknown search).
     *
     * @param list<string> $argv
     */
    public function start(array $argv): ?int;

    /** False for an `unknown` search, which the server leaves undescribed. */
    public function isKnown(): bool;
}
