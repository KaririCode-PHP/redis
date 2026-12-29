# ADR-016: Credentials Providers, Re-authentication on Live Connections, TLS and the DSN

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Cloud identity tokens are short-lived (Microsoft Entra ID for Azure Managed
Redis, AWS IAM for ElastiCache), and a client that authenticates only when it
connects drops every connection when the token expires. Redis publishes
Entra ID libraries for Java and Node.js and Microsoft documents more
languages, but none for PHP; among the PHP clients only Valkey GLIDE does
IAM. Predis users reported `AUTH` failures after the 3.x upgrade (#1534,
#1543); phpredis's liveness check sends `AUTH` twice (#2536).

Connection URLs mix the address with the password. redis.io's guidance:
the scheme is lowercase, `rediss` means TLS, the database goes in the path,
username and password are percent-encoded, query parameters are not portable
between clients and some clients silently ignore unknown ones, and "a URL
often contains a password, so treat it as a secret ... keep it out of logs and
error messages".

### Prior Art

- `AUTH username password` re-authenticates a live connection (Redis 6.0
  ACLs); `HELLO 3 AUTH` authenticates during the handshake.
- redis-py `CredentialProvider` and its Entra ID extension; Lettuce and
  Jedis `RedisCredentialsProvider` with token renewal before expiry.
- redis.io "Connection URLs" (portable form
  `redis[s]://[[user][:password]@][host][:port][/db]`), and the provisional
  IANA registrations of `redis` and `rediss`.

## Decision

- **`CredentialsProvider`** returns `Credentials` (username, secret,
  optional expiry). `StaticCredentials` is the default; token providers for
  Entra ID, AWS IAM and Google Cloud live in separate packages, so the core
  has no cloud SDK dependency.
- **Renewal.** When credentials carry an expiry, each live connection sends
  `AUTH user token` with fresh credentials before the expiry (by default when
  80% of the lifetime has passed), piggy-backed on the next command's round
  trip. On `NOAUTH` or `WRONGPASS` the client fetches credentials once more,
  re-authenticates and retries the handshake once; a second failure raises
  RD_4751 (Unauthenticated).
- **The DSN parser is strict.** Accepted schemes: `redis`, `rediss`, `unix`
  (lowercase only), plus `redis+sentinel` and `rediss+sentinel` with several
  hosts, and `redis+cluster` for seed lists. Username and password are
  percent-decoded; the database comes from the path (`/2`); IPv6 hosts are
  bracketed. Query parameters are a closed list (SPEC-001 §10); an unknown
  one is an error (RD_4602), not silently ignored, because a misspelled
  `timeout` must not fall back to a default unnoticed.
- **Secrets stay secret.** `Credentials` and the parsed DSN redact the secret
  in `__debugInfo()`, string conversion and every exception and event; the
  persistent-connection key hashes the identity, never stores the password
  (ADR-008).
- **TLS** (`rediss`) always verifies the peer and the host name, sets
  SNI, and accepts a CA file, a client certificate and key (mutual TLS, which
  Redis 8.6 can map to an ACL user), and a minimum protocol version (TLS 1.2
  by default). Disabling verification is refused before opening a
  connection (RD_4603). Supply the deployment's trusted CA file instead.
  This corrects the earlier optional verification decision to comply with
  KaririCode Specification §23.3; no unverified TLS mode is supported.

## Consequences

### Positive

- Applications on Entra ID or IAM keep their connections across token
  renewals; a password never reaches a log through this package.

### Negative

- A DSN accepted by Predis with an unknown parameter fails here; the error
  names the parameter and the accepted list.

## Alternatives Considered

- **Reconnect when the token expires:** every connection drops at the same
  moment, with a latency spike and lost subscriptions.
- **Ignore unknown query parameters (node-redis, Jedis):** silent
  misconfiguration.

## References

- predis #1534, #1543; phpredis #2536; Microsoft Learn "Use Microsoft Entra
  ID for cache authentication" (Azure Managed Redis); redis.io Entra ID
  pages for Jedis and node-redis (SPEC-001 §1).
- redis.io "Connection URLs"; `redis-specifications/uri/redis.txt` and
  `rediss.txt`; Redis 8.6 release notes (TLS certificate authentication);
  OWASP ASVS 5.0 V12 (secure communication), V13 (configuration); ADR-008.
