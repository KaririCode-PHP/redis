#!/usr/bin/env bash
# Clones the official server sources the command catalog is generated from
# (ADR-001, ADR-006) at their pinned tags, into build/sources/. Only the
# command metadata is read from them; nothing is copied into the repository.
#
# Usage: tools/catalog/fetch.sh && composer catalog -- build/sources/redis build/sources/valkey
set -euo pipefail

REDIS_TAG="${REDIS_TAG:-8.12.2}"
VALKEY_TAG="${VALKEY_TAG:-9.2.2}"
TARGET="$(cd "$(dirname "$0")/../.." && pwd)/build/sources"

mkdir -p "$TARGET"
fetch() {
    local url="$1" tag="$2" dir="$3"
    if [ -d "$dir/.git" ]; then
        git -C "$dir" fetch --depth 1 origin "refs/tags/$tag:refs/tags/$tag"
        git -C "$dir" checkout --quiet "$tag"
    else
        git clone --quiet --depth 1 --branch "$tag" --filter=blob:none --sparse "$url" "$dir"
        git -C "$dir" sparse-checkout set src/commands
    fi
    echo "$dir at $(git -C "$dir" describe --tags) ($(git -C "$dir" rev-parse --short HEAD))"
}

fetch https://github.com/redis/redis.git "$REDIS_TAG" "$TARGET/redis"
fetch https://github.com/valkey-io/valkey.git "$VALKEY_TAG" "$TARGET/valkey"
