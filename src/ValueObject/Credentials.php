<?php

declare(strict_types=1);

namespace KaririCode\Redis\ValueObject;

use KaririCode\Redis\Exception\InvalidOptionException;

/**
 * A user name and its password or token, sent by the handshake (`HELLO 3
 * AUTH`, or `AUTH` on RESP2). The user `default` is the one a server with
 * only `requirepass` knows.
 *
 * Preconditions: the user name is not empty. The secret may be empty for an
 * ACL user marked `nopass`.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none. The secret never appears in dumps of the object,
 * exceptions or reuse keys (ADR-016): `__debugInfo()` prints `***`.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\ValueObject\Credentials;
 *
 * $sample = bin2hex(random_bytes(8));
 * $credentials = new Credentials(username: 'app', secret: $sample);
 * assert($credentials->secret === $sample);
 * assert($credentials->__debugInfo() === ['username' => 'app', 'secret' => '***']);
 * ```
 *
 * References: ADR-016; SPEC-001 §10.4, §11.
 *
 * @api
 */
final readonly class Credentials
{
    private const string REDACTED = '***';

    /** @throws InvalidOptionException when the user name is empty */
    public function __construct(
        public string $username = 'default',
        #[\SensitiveParameter]
        public string $secret = '',
    ) {
        if ($username === '') {
            throw InvalidOptionException::usernameEmpty();
        }
    }

    /** @return array{username: string, secret: string} */
    public function __debugInfo(): array
    {
        return ['username' => $this->username, 'secret' => self::REDACTED];
    }
}
