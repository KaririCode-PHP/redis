<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Enum\IoFault;

/**
 * A transport's account of an I/O step that failed: what went wrong and,
 * when the system said something, its own words ("Connection refused", an
 * OpenSSL reason). A transport returns it instead of throwing, so a
 * recorded script states a failure as plainly as bytes, and the connection
 * builds the exception where it adds the phase and the budget (ADR-003).
 *
 * Preconditions: `$detail` is the operating system's or the TLS library's
 * text, never a secret or a byte the server sent (errata E-047).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\IoFailure;
 * use KaririCode\Redis\Enum\IoFault;
 *
 * $failure = new IoFailure(fault: IoFault::Refused, detail: 'Connection refused');
 * assert($failure->fault === IoFault::Refused);
 * assert($failure->detail === 'Connection refused');
 * ```
 *
 * References: ADR-003; SPEC-001 §9.3.
 *
 * @api
 */
final readonly class IoFailure
{
    public function __construct(
        public IoFault $fault,
        public string $detail = '',
    ) {}
}
