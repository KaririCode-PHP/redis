<?php

declare(strict_types=1);

namespace KaririCode\Redis\Core\Execution;

/**
 * A Lua script and its SHA1 digest, computed once (SPEC-001 §8.6):
 * `Client::runScript()` sends `EVALSHA` with the digest and, when the
 * server does not have the script (`NOSCRIPT`, after a restart or a
 * failover), `EVAL` with the source, the same keys and arguments. A
 * read-only script runs with `EVALSHA_RO` and `EVAL_RO` (Redis 7.0, Valkey
 * 7.2), which the retries of §8.5 may repeat and replicas may serve.
 *
 * Preconditions: a read-only script writes nothing; the server refuses a
 * write inside `EVAL_RO`.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; the digest is computed once, here.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Core\Execution\Script;
 *
 * $release = Script::of("if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end return 0");
 * assert(strlen($release->sha1) === 40 && !$release->readsOnly);
 * assert(Script::readsOnly('return 1')->readsOnly);
 * ```
 *
 * References: redis.io "EVALSHA", "EVAL", "EVALSHA_RO", "EVAL_RO",
 * "Scripting with Lua"; ADR-002; ADR-013; SPEC-001 §8.6.
 *
 * @api
 */
final readonly class Script
{
    /** The SHA1 digest of the source, as `EVALSHA` names the script. */
    public string $sha1;

    private function __construct(
        public string $source,
        public bool $readsOnly,
    ) {
        $this->sha1 = sha1($source);
    }

    /** A script that may write. */
    public static function of(string $source): self
    {
        return new self($source, readsOnly: false);
    }

    /** A script that only reads. */
    public static function readsOnly(string $source): self
    {
        return new self($source, readsOnly: true);
    }
}
