# ADR-028: Instruction Lanes for the Request Path

## Status

Accepted (milestone M2); amended 2026-12-18: Devkit 1.9.2 sets the OPcache
option the lanes need

## Date

2026-12-18

## Context

An application calls the client while it serves a request: a cached page, a
session, a rate counter. A cost the client adds is paid by every such
request. The study found it happening: an upgrade of Predis added 80 to 100 ms
per request (#1618, ADR-025).

Specification 4.8.1 §13.4 (E-078) asks a component on the request path to
keep its speed with instruction lanes: a script whose instructions Devkit
counts under Valgrind's Cachegrind, in the `opcache` and `jit` modes, against
a committed baseline, with a tolerance of 1%. Instructions, unlike time, do
not move with the load of the machine; §13.4 records two runs of one lane
that differed by at most 21 instructions in 250 to 305 million. SPEC-001 §16
named the operations: the parser, the encoder, the slot calculation and a
pipeline of 1,000 commands.

## Decision

- **Four lanes** in `tools/quality/`, declared in `devkit.php` under
  `performance.benchmarks` and measured by `kcode perf:cachegrind`. A pass of
  each does the following:

  | Lane | One pass |
  | --- | --- |
  | `parser` | a new parser reads, in reads of 8 KiB, a list of 1,000 strings, a map of 100 fields, 100 doubles, 100 integers and a list of 100 pairs |
  | `encoder` | 1,000 commands are built, a third each of `SET` with an expiry, `HSET` with integers and `ZADD` with a float score, and encoded as one write |
  | `hash-slot` | the slot of 10,000 keys, half of them with a hash tag |
  | `pipeline` | `Client::pipeline()` sends 1,000 commands, `GET` and `INCR`, to a recorded transport: admission, the catalog's blocking and read-only lookups, encoding, parsing and the results; the handshake falls in the warm-up pass |

- **Each lane checks its own total** and exits 1 when it is off, so code that
  stops doing its work fails the lane instead of getting cheaper, as
  kariricode/data-structure's lane does (its ADR-002).
- **The baseline** is `tools/quality/devkit-instructions.json`, measured on
  PHP 8.4.28, in instructions per pass:

  | Lane | `opcache` | `jit` |
  | --- | ---: | ---: |
  | `parser` | 14,496,769 | 11,527,006 |
  | `encoder` | 20,209,710 | 16,252,254 |
  | `hash-slot` | 55,882,946 | 21,343,964 |
  | `pipeline` | 42,035,565 | 35,194,201 |

- **The runs load OPcache and use Devkit 1.9.2 or later.** OPcache leaves
  out of its cache a file younger than `opcache.file_update_protection`, 2
  seconds by default (PHP manual, OPcache runtime configuration). Devkit
  1.9.1 wrote its runtime probe just before the first run, so the two runs
  of the first lane could fall on either side of that age: the steady pass
  of `parser` in the `opcache` mode moved by 277,407 instructions, 1.9% of
  the lane, from one invocation to the next, and failed the gate. The
  baseline was recorded with the option at 0 in the environment of the run.
  Devkit 1.9.2 sets it itself in the `opcache` and `jit` modes (its #77 and
  #78); three runs of 1.9.2 with the default of 2 gave every lane within 16
  instructions of the baseline. `composer perf-cachegrind` runs the gate.

## Consequences

- A change that adds work to one of these paths fails its lane until the
  baseline is updated, in the same pull request and by a reviewed commit
  (§13.4).
- CI does not count the lanes. Counting needs Valgrind and the PHP build of
  the baseline: CI installs PHP 8.4.29 today, and Devkit cannot decide an
  absolute count measured on another PHP version than the baseline's (exit
  2). CI runs each lane once, so a change that breaks one or its total
  fails there, and PHPStan analyses `tools/quality`. `composer
  perf-cachegrind` counts them locally, and the quality record of each
  milestone records the run. M8, which delivers the performance gate,
  decides whether CI counts them on a pinned PHP build.
- No method trades a budget of §13 for speed: the complexity baseline stays
  empty, so there is no `hot-path:<lane>` entry (§13.5).
- The probe's age was a defect of Devkit 1.9.1, which 1.9.2 fixed: the
  environment of a run needs only OPcache loaded.

## Alternatives Considered

- **Times in CI.** Rejected: shared runners make time noisy, and §13.4 lets
  no gate hold a time against a committed number.
- **Lanes compared by ratio to a reference lane.** Rejected: a ratio survives
  a new PHP build, but the reference lane itself is an absolute count, which
  Devkit leaves undecided on another PHP version, so CI still could not run
  the gate.
- **One lane for every operation**, as kariricode/data-structure has.
  Rejected: SPEC-001 §16 names four operations, and a lane per operation
  shows which one got slower.

## References

- KaririCode Specification 4.8.1 §13.4 (E-078) and §13.5 (E-079).
- SPEC-001 §16; ADR-025 (the study's complaints).
- KaririCode Devkit 1.9.2, `kcode perf:cachegrind` (its SPEC-015 and ADR-027),
  and the fix of the probe's age (KaririCode-PHP/devkit#77, #78).
- kariricode/data-structure ADR-002, the structures lane.
- PHP manual, OPcache runtime configuration, `opcache.file_update_protection`:
  https://www.php.net/manual/en/opcache.configuration.php

## DevKit 1.14.0 calibration record

The historical counts above are retained for traceability. On 2026-12-26,
the maintainer authorized a controlled calibration only when the unchanged
main already fails and the candidate introduces no instruction regression.

Main `5a04ea7f48a943d4cc1cf83888123cdb131a5f68` and migration candidate
`522341d4bb02291dac6bf6bce46ebf39717677e8` were measured in the same
checkout path, with identical runtime lock, vendor tree, source, lane
scripts, PHP 8.4.28 and 1% tolerance. Two alternating pairs (A/B/B/A)
returned identical instruction counts in all eight lanes and zero GC runs:

| Lane | Mode | Original reference | Main A1/A2 and candidate B1/B2 | Calibrated main |
| --- | --- | ---: | ---: | ---: |
| parser | opcache | 14,496,769 | 14,693,886 | 14,693,886 |
| parser | jit | 11,527,006 | 11,525,198 | 11,525,160 |
| encoder | opcache | 20,209,710 | 20,268,502 | 20,268,502 |
| encoder | jit | 16,252,254 | 16,178,844 | 16,178,844 |
| hash-slot | opcache | 55,882,946 | 56,534,724 | 56,534,724 |
| hash-slot | jit | 21,343,964 | 21,390,039 | 21,390,039 |
| pipeline | opcache | 42,035,565 | 42,673,051 | 42,673,032 |
| pipeline | jit | 35,194,201 | 35,001,120 | 35,001,065 |

The original main already exceeded the limit in parser, hash-slot and
pipeline OPcache lanes. The new reference was generated exclusively on the
detached, clean main by `kcode --no-docker perf:cachegrind --update-baseline`;
no candidate measurement was used as the reference. No workload, runtime
implementation, method or tolerance was changed. The final candidate must
still pass every lane against this independently measured reference.
