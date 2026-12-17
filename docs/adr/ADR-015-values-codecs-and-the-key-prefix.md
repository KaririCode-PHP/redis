# ADR-015: Values Are Bytes; Codecs and the Key Prefix Are Explicit and Client-Neutral

## Status

Accepted — design baseline for 1.0.0

## Date

2026-12-16

## Context

Data written by one PHP client is often unreadable by another, which turns a
client migration into a data migration:

- phpredis's serializer and compression options (`OPT_SERIALIZER`,
  `OPT_COMPRESSION` with lzf, zstd or lz4) write bytes Predis cannot read;
  lzf support alone has a 26-comment thread (phpredis #1477).
- Credis returns `HMGET` in different shapes in its pure-PHP and phpredis
  modes (#84).
- Valkey GLIDE lacked phpredis's `OPT_PREFIX` (#342), and both phpredis and
  Predis apply their prefix to some commands and skip raw commands (nosql
  ADR-012, ADR-015).
- kariricode/nosql already decided that values are strings and that the
  prefix belongs to the client (nosql ADR-014, ADR-015), applying it to the
  keys of its typed commands.

### Prior Art

- Redis strings are byte sequences; the protocol carries bulk strings.
- redis.io "Command key specifications": key positions for every command,
  including modules, as the server knows them.
- kariricode/serializer: encoders for PHP values, coded SER 3500–3599.
- kariricode/tenancy: tenants isolated by key prefix (nosql ADR-015 cites its
  cache scope).

## Decision

- **The client reads and writes bytes.** Values, fields, members and stream
  entries are `string`; counters `int` or `float`. The client never serializes
  or compresses on its own.
- **Codecs are opt-in and named**, attached to the modules that store PHP
  values: the client-side cache, the session handler, the lock metadata. A
  `Codec` port (`encode(mixed): string`, `decode(string): mixed`) has
  adapters for kariricode/serializer and for the formats phpredis writes (PHP
  `serialize`, igbinary, JSON, msgpack; lzf, zstd and lz4 compression when
  their extensions are loaded), so an application can read data phpredis
  wrote while it migrates. `unserialize()` runs only with an allow-list of
  classes, never `true`.
- **The key prefix is applied from the key specifications** (ADR-006), so it
  covers every command the catalog or `COMMAND INFO` knows, module commands
  and script `KEYS` included; keys in replies (`SCAN`, `BLPOP`, `XREAD`,
  `KEYS`) are stripped, and a key outside the prefix in a reply is reported
  as an unexpected reply (RD_4552). `SCAN MATCH` patterns have their glob
  characters escaped in the prefix. Channel names take the prefix only when
  configured, because channels are not keys. `FLUSHDB`, `FLUSHALL`, `DBSIZE`,
  `KEYS *` and `RANDOMKEY` reach beyond any prefix and are refused under one
  (RD_4662). A prefix is at most 256 bytes and holds no whitespace or control
  characters (RD_4506).
- **One shape per command**, whatever the transport or protocol: the typed
  decoders (ADR-026) define it, and the conformance suite runs every typed
  command against RESP2 and RESP3 and compares.

## Consequences

### Positive

- Bytes written by this client are readable by every client; bytes written by
  phpredis are readable through an explicit codec.
- A tenant prefix cannot be bypassed by a command the client did not
  anticipate.

### Negative

- Applications that relied on phpredis's transparent serializer encode
  values themselves, or attach a codec where the module supports one.

## Alternatives Considered

- **A serializer option on the client (phpredis):** each deployment stores
  different bytes for the same call, the problem described above.
- **Prefix only on typed methods (nosql 4.x):** leaves module and generic
  commands unprefixed.

## References

- phpredis #1477; Credis #84; GLIDE #342; kariricode/nosql ADR-012, ADR-014,
  ADR-015; kariricode/tenancy (cache scope).
- redis.io "Command key specifications"; OWASP ASVS 5.0 V1.5 (safe
  deserialization); ADR-006; ADR-026.
