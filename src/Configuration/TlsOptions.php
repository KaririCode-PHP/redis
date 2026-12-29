<?php

declare(strict_types=1);

namespace KaririCode\Redis\Configuration;

use KaririCode\Redis\Exception\ConflictingOptionsException;
use KaririCode\Redis\Exception\InvalidOptionException;
use KaririCode\Redis\Exception\TlsUnavailableException;

/**
 * TLS for a connection (`rediss`): the peer certificate and its host name
 * are always verified, SNI is sent, TLS 1.2 is the lowest version
 * accepted, and a client certificate with its key gives mutual TLS.
 *
 * Preconditions: ext-openssl is loaded when TLS is on (RD_4605); the
 * verification must be enabled (RD_4603); the minimum version is `1.2` or
 * `1.3`; a key file comes with its certificate
 * file; files are given only when TLS is on. Whether the files exist is
 * found out by the TLS handshake (RD_4623).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 * ```php
 * use KaririCode\Redis\Configuration\TlsOptions;
 *
 * $tls = new TlsOptions(enabled: true);
 * $context = $tls->contextOptions('cache.internal');
 * assert($tls->verify && $tls->minimumVersion === '1.2');
 * assert($context['verify_peer'] === true && $context['verify_peer_name'] === true);
 * ```
 *
 * References: ADR-016; SPEC-001 §10.3, §11.
 *
 * @api
 */
final readonly class TlsOptions
{
    private const array VERSIONS = ['1.2', '1.3'];

    /**
     * @throws InvalidOptionException when verification is disabled or the minimum version is not 1.2 or 1.3
     * @throws ConflictingOptionsException when the options contradict each other
     * @throws TlsUnavailableException when TLS is on and ext-openssl is not loaded
     */
    public function __construct(
        public bool $enabled = false,
        public bool $verify = true,
        public string $caFile = '',
        public string $certFile = '',
        public string $keyFile = '',
        public string $minimumVersion = '1.2',
        public string $serverName = '',
    ) {
        if (!$verify) {
            throw InvalidOptionException::tlsVerificationRequired();
        }

        if (!in_array(needle: $minimumVersion, haystack: self::VERSIONS, strict: true)) {
            throw InvalidOptionException::tlsVersionUnknown();
        }

        if ($keyFile !== '' && $certFile === '') {
            throw ConflictingOptionsException::keyWithoutCertificate();
        }

        // A key file needs its certificate (checked above), so the certificate stands for both.
        if (!$enabled && array_any([$caFile, $certFile, $serverName], static fn(string $setting): bool => $setting !== '')) {
            throw ConflictingOptionsException::tlsFilesWhileOff();
        }

        if ($enabled && !extension_loaded('openssl')) {
            throw TlsUnavailableException::opensslMissing();
        }
    }

    /**
     * The `ssl` stream context options for a connection to `$host`.
     *
     * @return array<string, bool|int|string>
     */
    public function contextOptions(string $host): array
    {
        $options = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'peer_name' => $this->serverName !== '' ? $this->serverName : $host,
            'crypto_method' => $this->minimumVersion === '1.3'
                ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
                : STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];

        $files = ['cafile' => $this->caFile, 'local_cert' => $this->certFile, 'local_pk' => $this->keyFile];

        return $options + array_filter($files, static fn(string $file): bool => $file !== '');
    }
}
