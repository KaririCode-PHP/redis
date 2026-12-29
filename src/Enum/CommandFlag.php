<?php

declare(strict_types=1);

namespace KaririCode\Redis\Enum;

/**
 * A command flag as the server's command metadata spells it (`READONLY`,
 * `BLOCKING`, `WRITE`); the client reads replica eligibility, blocking
 * deadlines and script restrictions from these flags (ADR-006, ADR-009,
 * ADR-013).
 *
 * Preconditions: values are the official tokens of `src/commands/*.json`
 * and of the third element of a `COMMAND INFO` reply. Backed by those
 * tokens (ARFA 1.3 E-003): the catalog maps the metadata with `from()`.
 *
 * Thread-safety: enum cases are immutable singletons.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Enum\CommandFlag;
 * use KaririCode\Redis\Core\Catalog\CommandCatalog;
 *
 * $command = new CommandCatalog()->find('BLPOP');
 * assert(CommandFlag::from('BLOCKING') === CommandFlag::Blocking);
 * assert($command?->has(CommandFlag::Blocking) && $command->isBlocking());
 * ```
 *
 * References: redis.io "COMMAND" (flags); ADR-006.
 *
 * @api
 */
enum CommandFlag: string
{
    case Admin = 'ADMIN';
    case AllowBusy = 'ALLOW_BUSY';
    case AllDatabases = 'ALL_DBS';
    case Asking = 'ASKING';
    case Blocking = 'BLOCKING';
    case DenyOom = 'DENYOOM';
    case Experimental = 'EXPERIMENTAL';
    case Fast = 'FAST';
    case Internal = 'INTERNAL';
    case Loading = 'LOADING';
    case MayReplicate = 'MAY_REPLICATE';
    case NoAsyncLoading = 'NO_ASYNC_LOADING';
    case NoAuth = 'NO_AUTH';
    case NoMandatoryKeys = 'NO_MANDATORY_KEYS';
    case NoMulti = 'NO_MULTI';
    case NoScript = 'NOSCRIPT';
    case OnlySentinel = 'ONLY_SENTINEL';
    case Protected = 'PROTECTED';
    case PubSub = 'PUBSUB';
    case ReadOnly = 'READONLY';
    case ScriptRunner = 'SCRIPT_RUNNER';
    case Sentinel = 'SENTINEL';
    case SkipMonitor = 'SKIP_MONITOR';
    case SkipSlowlog = 'SKIP_SLOWLOG';
    case Stale = 'STALE';
    case TouchesArbitraryKeys = 'TOUCHES_ARBITRARY_KEYS';
    case Write = 'WRITE';
}
