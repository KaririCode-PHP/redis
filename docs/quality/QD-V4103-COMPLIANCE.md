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
error codes from a genuine network failure. 34 public types still need
runnable examples. Both increments
changes docblocks only and does not revise runtime code or toolchain locks.

## Outstanding admission evidence

This record does not replace exact-revision quality, coverage, mutation,
architecture, security, performance, SBOM and owner-governed G6 results.
All applicable gates must have fresh, reproducible evidence bound to the
release candidate before release. No gate or threshold has been modified.
