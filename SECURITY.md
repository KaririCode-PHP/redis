# Security Policy — kariricode/redis

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, target
level 2 (`extra.kariricode.asvs` in `composer.json`), KaririCode
Specification 4.11.1 §12, §20–§24 and §32.

## Policy boundaries

This policy covers official KaririCode releases and this repository's
published material. An upstream flaw is in scope even if first found in a
downstream application. Use synthetic data in reports; do not send credentials,
customer data, or production dumps.

Application teams review their integrations and operate their own deployments.
This policy does not offer incident response for third-party systems, a fixed
service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under
applicable law. This policy is not permission to test any system.

## Reporting a vulnerability

E-mail [security@kariricode.org](mailto:security@kariricode.org) with a description, the affected
version and a minimal reproduction. Do not open a public issue for
vulnerabilities.

## Risk-based remediation targets

The maintainer records a private tracking identifier, the affected versions,
the severity and exploitability, the owner, and the remediation deadline.
The Specification §24.6 handling process remains in force: acknowledge a
report within seven calendar days and triage within fourteen, with exposed
credentials and exploited vulnerabilities handled first.

| Confirmed risk | Remediation target |
|---|---|
| Critical or actively exploited | Immediate triage; remediate within 7 calendar days |
| High | Remediate within 30 calendar days |
| Medium | Remediate within 90 calendar days |
| Low | Remediate within 180 calendar days |

These are risk-based engineering targets, not a service-level guarantee;
an earlier
deadline imposed by the incident, a stricter policy, or law takes priority.
The owner may explicitly approve a time-limited exception with documented
scope, rationale, compensating mitigation and expiry. Review the exception
before expiry; it never converts failed or incomplete mandatory release
controls into a pass. Validate the fixed revision through all applicable
quality and security gates and coordinate disclosure under §24.6.

## Supported Versions

| Version | Status |
|---|---|
| unreleased (`main`) | In development; no version is supported until 1.0.0 |

## Threat Model

The package carries an application's commands to a Redis or Valkey
server and the replies back (SPEC-001 §11). The application, its
configuration and its Lua scripts are trusted; the values and keys it
sends may come from users; the bytes that come back are not trusted, since
a compromised server, a proxy or the network can send anything.

The threats that the encoder, the parser, the command catalog and the
exceptions answer, without a server:

- **A value read as a command.** A key or value with CRLF in it, or a
  crafted name, could end one command and start another if the client wrote
  inline commands or interpolated names. The encoder writes every argument
  as a bulk string with its length, and command names are checked against
  `\A[A-Za-z][A-Za-z0-9._-]*\z` before anything is written (ADR-005).
- **A reply that exhausts memory or the stack.** A header can announce a
  512 GB string, a billion elements or a nesting a recursive parser cannot
  return from. Every header is checked against `ParserLimits` before its
  payload is buffered, the parser keeps its own stack instead of recursing,
  and a line without CRLF is refused once it passes the line limit.
- **A malformed reply taken for a value.** A non-canonical number, a double
  outside the grammar or an odd map could be read as something else. The
  parser refuses them (RD_4650), and the connection that owns it is then
  discarded, since the stream position is unknown (ADR-008).
- **A command sent to the wrong node.** In cluster mode, a key read wrongly
  routes a write to a node that does not own it. Key extraction follows the
  server's own rules and is checked against `COMMAND GETKEYS` of both
  servers.
- **Secrets in messages.** Exception messages never include argument
  values; a name that is refused is quoted with control characters
  neutralised.
- **A fault of the server shown to the application's caller.** An edge
  answers an exception of a client-fault family with a 4xx and, for
  Validation, Protocol and NotFound, shows its message (Specification
  ADR-001). Every exception of the package is Runtime, DeadlineExceeded or
  Configuration, which an edge answers with its generic text and a
  correlation ID, so commands, limits and class names stay in the logs
  (CWE-209, ADR-027).

The connections and the routing add these controls:

| Asset or threat | Component control | Residual obligation |
|---|---|---|
| TLS peer identity and confidentiality | TLS verifies both peer trust and the expected host name; disabled verification is rejected before a connection opens (RD_4603). | Require TLS where the deployment needs encryption, supply the trusted CA store, and configure server-side certificate and ACL policies. Plain TCP or a Unix socket remains an explicit configuration choice. |
| Credentials and diagnostics | Credentials, DSNs and configuration redact secrets; authentication errors do not cause a protocol fallback. | Obtain credentials from the application's protected configuration; do not log input or raw commands. This revision has no credential provider: the credentials are the ones of the configuration. |
| An uncertain exchange after connection failure | Incomplete, malformed or abandoned exchanges poison the connection. Unknown execution never becomes a success; retry uses the configured idempotency and execution rules (ADR-008, ADR-012). | Treat uncertain effects as uncertain and independently reconcile non-idempotent writes. |
| A stale Sentinel resolution | The selected node is checked with `ROLE` before sending the caller's command; failed connection or primary-role changes trigger rediscovery. | Configure trusted Sentinels and network access, including TLS where required; Sentinel convergence still defines the interval in which a live old primary can accept writes. |
| Servers that a cluster node names | The slot map and the redirects of a node tell the client where to connect. Every such connection has the TLS checks and the credentials of the configuration, and a command that is redirected more than five times fails (RD_4700). | Trust every node of the cluster with the credentials. Restrict network access to the nodes and use TLS, so that no other server can answer in their place. |
| A decision on an old value | Reads go to the primary unless the application chooses a replica (ADR-013). | Ask the primary for every read that decides about access, a balance or a lock: a replica may not have the last write yet. |
| A peer that stops responding | Connection, read and operation budgets and parser limits bound configured waits and reply processing. | Set application-appropriate deadlines and resource budgets; operating-system DNS timeouts retain the documented limitations. |

This revision has no subscriber, session handler, locks, credential providers
or failover across endpoints. This policy claims nothing about them.

## ASVS 5.0

Level 2 is the target. These are the controls of the component and
the tests behind the scoped claim; deployment requirements remain with the
application and the server.

| Control | Test |
|---|---|
| V1.2.4 — arguments are data, never commands | `EncoderTest::keepsCarriageReturnsAndLineFeedsInsideTheirBulkString`, `CommandTest::refusesNamesThatAreNotOneWord`, `ProtocolAgreementTest::roundTripsBinaryValuesAndNumbers` |
| V2.2.1 — input from the server validated by type and grammar | `ParserTest::refusesFramesTheGrammarForbids`, `ProtocolAgreementTest::readsEveryTypeTheServerSends` |
| V2.2.1, V15.1.3 — resource limits on input before it is buffered | `ParserTest::refusesWhatABoundExceedsBeforeBufferingIt`, `ParserTest::usesTheDocumentedLimitsByDefault` |
| V16.5.1, V16.5.3 — errors fail closed, coded, without secrets | `ExceptionsTest`, the conformance rules on named constructors and contract families, `ArfaConformanceTest::noExceptionIsAFaultOfTheCaller` |
| Keys routed as the server reads them | `KeyExtractorTest`, `NativeKeyExtractorTest`, `KeyExtractionAgreementTest` |
| No shared mutable state | the conformance rules on static and service state |
| V12.1.1 — TLS protocol floor | `ClientConfigTest::buildsTheTlsContextOfAConnection`, `StreamTransportTest::negotiatesTlsAndVerifiesTheServer` |
| V12.3.2, V12.3.4 — peer and host name verification, configured trust store | `ClientConfigTest::refusesToDisableTlsVerification`, `DsnTest::refusesAParameterValueOutOfRange`, `StreamTransportTest::negotiatesTlsAndVerifiesTheServer`, `StreamTransportTest::refusesAServerItCannotVerify`, `StreamTransportTest::refusesACertificateForAnotherName` |
| V16.5.1 — redaction and authentication failure | `DsnTest::neverRepeatsTheSecret`, `ConnectionTest::failsWrongCredentialsWithoutFallingBack`, `ConnectionTest::namesTheCommandAndItsSubcommandButNeverAnArgument` |
| V16.5.2, V16.5.3 — secure recovery and rejection of unknown outcome | `ConnectionTest::failsAReadThatTimesOutAndNeverReadsItsBytesAgain`, `ConnectionTest::discardsTheConnectionWhenAReplyBreaksTheGrammar`, `DefaultRetryPolicyTest::neverRetriesWhatMayHaveRunOrWillFailAgain`, `SentinelRouterTest::failsWithTheRoleMismatchWhenTheDeadlineComesBeforeThePause`, `SentinelTest::writesToTheNewPrimaryAfterAFailover` |
| V15.1.1 — risk-based dependency remediation | See the owner-approved risk-based targets above. |
| V15.1.2 — inventory and dependency audits | committed locks, `kcode sbom`, `composer security` |
| No secrets committed | `kcode secret:scan` and its self-test |

ASVS V12.3.1 (encryption of deployed service connections), V12.1.2
(cipher-suite policy), V12.1.3 (server-side verification of client certificates),
V13.3.1–V13.3.2 (application secrets management and least privilege), and
business authorization are integration obligations. This client neither sets
the server's TLS and authorization policy nor supplies an application vault.
The level that `composer.json` declares is the target of this component. It is
not the result of an independent audit, and it does not say that an application
that uses the client satisfies ASVS.

## Fail-closed verification

Run `kcode test --group=fail-closed` to execute the existing controls for
malformed frames, rejected limits, command-name injection, line breaks inside
a value, commands the client does not send, keys outside the prefix, handshake
refusals and interrupted or invalid replies, using the recorded transport fault
fixtures. TLS configuration rejection and retry/Sentinel refusal controls are
also selected, and `composer security` runs the group; real TLS and Sentinel
integration cases remain in the full suite.

## Supply Chain

- Runtime dependencies are `kariricode/contract` and `kariricode/exception`;
  nothing outside the ecosystem. The package opens network connections only to
  the endpoints of the configuration and to the primary that its Sentinels
  name, and starts no process.
- The command catalog is generated from the official metadata at pinned
  tags; the generator records the commit and a SHA-256 of the files it read,
  and the conformance suite fails when the committed table differs from
  what those sources give. Only facts are committed, never the text of the
  sources (ADR-006).
- `composer.lock` is committed, resolved from Packagist, with no path
  repository and no `require-dev`.
- `composer security` validates the manifest and the lock, audits the lock
  and the toolchain lock (`.kcode/composer.lock`) for advisories, scans the
  tree for secrets (`kcode secret:scan`) and runs the `fail-closed` group.
- `composer sbom` writes a CycloneDX 1.5 document (`kcode sbom`); CI keeps
  it as a build artifact.
- The toolchain is pinned in `devkit.php` and `devkit.lock`; CI installs
  the signed and attested DevKit release that `.github/workflows/ci.yml` names,
  with a verified SHA-256, pins every action by its full commit SHA,
  builds Redis 8.12.2 and Valkey 9.2.2 from their tags with the commit
  checked, and runs the dependency review on pull requests.
- Release tags are created and signed by the maintainer (Specification 4.11.1
  §32.2).

## Hardening checklist for applications

- Require TLS for protected service connections and use the correct trusted
  CA and expected server name. Do not disable verification; such
  configurations are refused.

- Keep `ParserLimits` at their defaults, or lower them to what your
  commands return; raise one only for a reply you expect.
- Mark the keys of module commands with `Key`, so the key prefix and
  routing see them (ADR-015).
- Treat a `MalformedFrameException` or a `ReplyLimitExceededException` as
  the end of that connection.
