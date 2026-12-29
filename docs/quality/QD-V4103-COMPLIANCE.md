# QD-V4103-COMPLIANCE: kariricode/redis

**Status: INCOMPLETE — not admitted.** Development candidate through M3;
review baseline `cb374b4d12c95ac69bf3dd1e87e5a1a2538f13c8` (PR #9).
The M4 prototype is a separate draft (PR #7); it is not part of this candidate.
The existing package declaration is Specification 4.8.1, ARFA 1.3 level 1
and ASVS 5.0 level 2. Current normative Specification 4.10.3 is the review
reference. No release or expanded conformance declaration is asserted.

## Documentation follow-up (§17)

The README provides an offline protocol example, a separately runnable local
client example and explicit development-only installation instructions. All
examples that require external services are identified. The historical M3
record is [QD-V480-COMPLIANCE](QD-V480-COMPLIANCE.md); its measurements are
not evidence for this successor. Public type inventory: 143 `@api`, 23
`@internal` and zero `@experimental` types. The starting revision has 115
public API types without a runnable fenced example. The candidate requires
continued content review of C1–C5 and execution of its documentation examples.

The first API documentation increment replaces 25 short-form examples in
value objects, RESP3 replies and configuration with executable behavior
assertions. A second increment adds 56 exception examples, distinguishing
observed diagnostics, real local configuration/protocol rejection and stable
error codes from a genuine network failure. A third increment adds the
remaining 34 examples for enums, command contracts, the client and its
transport. Every one of the 143 API type docblocks now has the C2–C5
labels and a runnable fenced example. The reviewed documentation suite
with DevKit 1.14.2 executed 154 examples successfully and skipped three
explicitly illustrative service-dependent fragments. The README quickstart
was separately executed against a disposable Redis 8.0.2 loopback server,
and StreamTransport demonstrates a private local socket exchange. Recorded
transport examples verify emitted bytes and interpreted results without
claiming to be server integration tests. All three increments change
docblocks only and do not revise runtime code or toolchain locks. The
source examples were checked against the actual APIs; an independent
review of the remaining normative criteria and fresh admission evidence
are still necessary.

## Hosted M3 evidence on predecessor `8fbf2510`

The exact predecessor [CI run 52128165002](https://github.com/KaririCode-PHP/redis/actions/runs/52128165002)
was successful with real Redis 8.12.2 and Valkey 9.2.2 and Sentinel fixtures.
It supersedes the older local service-blocked evidence, but not the need for
new validation of the TLS-correction successor.

| Control | Exact predecessor observation |
|---|---|
| PHP 8.4 and full real-service suites | 1,725 tests / 55,564 assertions, PASS |
| PHP 8.5 lowest dependencies | 1,469 tests / 38,232 assertions, 3 skips; PASS |
| Style, PHPStan, Psalm, governed complexity | PASS; 938 methods, zero accepted breaches |
| Algorithmic cost and instruction-lane total validation | PASS; 166 files, zero findings |
| Executable documentation | 154 passed, 3 illustrative, zero failures |
| Mutation | MSI 99.14%, 100% mutation code coverage; 3,610 generated, 3,396 direct kills, 31 escaped, 152 errors, 31 timeouts |
| Dependencies, secret scan, SBOM | PASS; 115 components, 214 edges, zero unresolved requirements |
| Specification declaration | 7 passed, 1 warning (historical package 4.8.1 versus embedded 4.10.1) |

A subsequent review detected an explicit option to disable TLS peer and host
name verification that contradicted Specification §23.3. The successor
refuses that configuration before connecting and tests the refusal. The
predecessor evidence is not a verdict for the revised source. The successor was reviewed locally with PHP 8.4.29 and admitted DevKit
1.14.2: 1,434 unit tests / 13,917 assertions (one environmental skip),
40 conformance tests / 24,331 assertions (one environmental skip), 92
fail-closed tests / 243 assertions without skips, and the independent
transport configuration rejection test. Style, PHPStan max, Psalm 1,
complexity (939 methods, zero accepted breaches), perf:audit (166 files,
zero findings), all 154 documentation examples, secret scan, specification
check (historic declaration warning only), and the unchanged four workload
totals passed. The supplemental focused mutation run of the three changed
source files under unit coverage killed 136 of 137 mutants (99.27% MSI,
100% mutation code coverage), with one residual branch depending on the
presence of ext-openssl. It is not the full service-backed mutation gate.
Fresh full service-backed hosted controls, the exact absolute instruction
lane on its recorded environment, and the owner-governed G6 receipt
remain necessary. SPEC-001 places the first stable 1.0.0 release at milestone M8,
not this M3 draft.

## Outstanding admission evidence

This record does not replace exact-revision quality, coverage, mutation,
architecture, security, performance, SBOM and owner-governed G6 results.
All applicable gates must have fresh, reproducible evidence bound to the
release candidate before release. No gate or threshold has been modified.
