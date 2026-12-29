<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * A flag of a key specification: one access type (`RO`, `RW`, `OW`, `RM`),
 * the logical operations on the value, and the markers that change how the
 * key is used (`NOT_KEY`, `INCOMPLETE`, `VARIABLE_FLAGS`).
 *
 * Preconditions: values are the official tokens of the key specifications.
 * Backed by those tokens (ARFA 1.3 E-003): the catalog maps the metadata
 * with `from()`.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\KeyFlag;
 * use KaririCode\Redis\Core\Catalog\CommandCatalog;
 *
 * $keys = new CommandCatalog()->find('GET')?->keySpecs[0];
 * assert(KeyFlag::from('RO') === KeyFlag::ReadOnly && $keys?->has(KeyFlag::ReadOnly));
 * ```
 *
 * References: redis.io "Command key specifications" (flags); ADR-006.
 *
 * @api
 */
enum KeyFlag: string
{
    case ReadOnly = 'RO';
    case ReadWrite = 'RW';
    case Overwrite = 'OW';
    case Remove = 'RM';
    case Access = 'ACCESS';
    case Update = 'UPDATE';
    case Insert = 'INSERT';
    case Delete = 'DELETE';
    case NotKey = 'NOT_KEY';
    case Incomplete = 'INCOMPLETE';
    case VariableFlags = 'VARIABLE_FLAGS';
}
