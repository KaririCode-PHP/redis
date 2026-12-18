<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

/**
 * What a pop from one of several lists took (ADR-014): the key it came
 * from and the elements, in the order popped; `BLPOP` and `BRPOP` take one
 * element, `LMPOP` and `BLMPOP` up to their count.
 *
 * Preconditions: at least one element, as the server pops none only when
 * it replies null.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\ListPop;
 *
 * $pop = new ListPop(key: 'jobs', elements: ['job:7']);
 * assert($pop->key === 'jobs' && $pop->elements === ['job:7']);
 * ```
 *
 * References: redis.io "BLPOP", "BRPOP", "LMPOP", "BLMPOP"; ADR-014;
 * ADR-026; SPEC-001 §8.1.
 *
 * @api
 */
final readonly class ListPop
{
    /** @param non-empty-list<string> $elements */
    public function __construct(
        public string $key,
        public array $elements,
    ) {}
}
