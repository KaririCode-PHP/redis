# KaririCode Redis

A Redis and Valkey client for PHP 8.4, written from the official protocol
specification and the official command metadata, part of the
[KaririCode Framework](https://kariricode.org).

> **Status: design.** No release yet. The architecture decisions and the
> specification are being written first, in [`docs/`](docs/), and the code
> follows them in pull requests. Do not depend on this package until a tagged
> release appears.

## Why another client

Three studies of the PHP clients that exist today (Predis, phpredis, Relay,
Valkey GLIDE for PHP, amphp/redis, clue/reactphp-redis and Credis) found the
same gaps: errors that do not say what failed, connections reused in an
unknown state, failover that does not recover in long-running workers, Redis
Cluster that refuses commands the client does not know, minor releases that
change behaviour, and server features (RESP3, client-side caching, command
metadata, compare-and-set without Lua) that no PHP client uses. This package
is designed around those findings; each decision records the evidence it
answers.

## License

[MIT](LICENSE) © Walmir Silva / KaririCode Framework.
