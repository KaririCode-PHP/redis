# Security Policy — kariricode/redis

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, target
level 2 (`extra.kariricode.asvs` in `composer.json`), KaririCode
Specification 4.8.1 §12, §20–§24 and §32.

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

The package will carry an application's commands to a Redis or Valkey
server and the replies back (SPEC-001 §11). The application, its
configuration and its Lua scripts are trusted; the values and keys it
sends may come from users; the bytes that come back are not trusted, since
a compromised server, a proxy or the network can send anything.

The threats milestone M1 answers, in the layers that need no server:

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

Connections, TLS, credentials and their threats (credentials in logs or
dumps, a connection reused in an unknown state, a host that does not
answer) arrive with milestones M2 to M7, with their own controls in
SPEC-001 §11.

## ASVS 5.0

Level 2 is the target. The controls of M1 map to these tests:

| Control | Test |
|---|---|
| Arguments are data, never commands (V1 encoding) | `EncoderTest::keepsCarriageReturnsAndLineFeedsInsideTheirBulkString`, `CommandTest::refusesNamesThatAreNotOneWord`, `ProtocolAgreementTest::roundTripsBinaryValuesAndNumbers` |
| Input from the server validated by type and grammar (V1, V2) | `ParserTest::refusesFramesTheGrammarForbids`, `ProtocolAgreementTest::readsEveryTypeTheServerSends` |
| Resource limits on input before it is buffered (V2, V13) | `ParserTest::refusesWhatABoundExceedsBeforeBufferingIt`, `ParserTest::usesTheDocumentedLimitsByDefault` |
| Errors fail closed, coded, without secrets (V16) | `ExceptionsTest`, the conformance rules on named constructors and contract families, `ArfaConformanceTest::noExceptionIsAFaultOfTheCaller` |
| Keys routed as the server reads them | `KeyExtractorTest`, `NativeKeyExtractorTest`, `KeyExtractionAgreementTest` |
| No shared mutable state | the conformance rules on static and service state |
| No secrets committed | `kcode secret:scan` and its self-test |

## Fail-closed verification

Run `kcode test --group=fail-closed` to execute the existing controls for
malformed frames, rejected limits, command-name injection, handshake refusals
and interrupted or invalid replies, using the recorded transport fault fixtures.

## Supply Chain

- Runtime dependencies are `kariricode/contract` and `kariricode/exception`;
  nothing outside the ecosystem. No file, process or network access in M1.
- The command catalog is generated from the official metadata at pinned
  tags; the generator records the commit and a SHA-256 of the files it read,
  and the conformance suite fails when the committed table differs from
  what those sources give. Only facts are committed, never the text of the
  sources (ADR-006).
- `composer.lock` is committed, resolved from Packagist, with no path
  repository and no `require-dev`.
- `composer security` validates the manifest and the lock, audits the lock
  and the toolchain lock (`.kcode/composer.lock`) for advisories, and scans
  the tree for secrets (`kcode secret:scan`).
- `composer sbom` writes a CycloneDX 1.5 document (`kcode sbom`); CI keeps
  it as a build artifact.
- The toolchain is pinned in `devkit.php` and `devkit.lock`; CI installs
  kcode 1.9.2 with a verified SHA-256, pins every action by its full commit
  SHA, builds Redis 8.12.2 and Valkey 9.2.2 from their tags with the commit
  checked, and runs the dependency review on pull requests.
- Release tags are created and signed by the maintainer (Specification 4.8.1
  §32.2).

## Hardening checklist for applications

- Keep `ParserLimits` at their defaults, or lower them to what your
  commands return; raise one only for a reply you expect.
- Mark the keys of module commands with `Key`, so the key prefix and
  routing see them (ADR-015).
- Treat a `MalformedFrameException` or a `ReplyLimitExceededException` as
  the end of that connection.
