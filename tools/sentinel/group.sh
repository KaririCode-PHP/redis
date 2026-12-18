#!/usr/bin/env bash
#
# Starts a Sentinel group for the integration suite (SPEC-001 §16): a
# primary, one replica and three Sentinels that watch it under SERVICE, all
# on 127.0.0.1, and waits until every Sentinel sees the replica and the two
# other Sentinels. The Sentinels declare a node down after 1 s, so the
# failover tests (S10) finish within seconds.
#
# Usage: tools/sentinel/group.sh SERVER SERVICE DIRECTORY PRIMARY_PORT REPLICA_PORT SENTINEL_PORT SENTINEL_PORT SENTINEL_PORT
#
# SERVER is a redis-server or valkey-server binary; its CLI, redis-cli or
# valkey-cli, must sit next to it. DIRECTORY receives the logs and the
# Sentinels' configuration files, which they rewrite.

set -euo pipefail

if [ "$#" -ne 8 ]; then
    echo "usage: $0 SERVER SERVICE DIRECTORY PRIMARY_PORT REPLICA_PORT SENTINEL_PORT SENTINEL_PORT SENTINEL_PORT" >&2
    exit 2
fi

server="$1"
service="$2"
directory="$3"
primary="$4"
replica="$5"
sentinels=("$6" "$7" "$8")
cli="$(dirname "$server")/$(basename "$server" -server)-cli"

mkdir -p "$directory"

"$server" --bind 127.0.0.1 --port "$primary" --save '' --appendonly no --dir "$directory" \
    --daemonize yes --logfile "$directory/node-$primary.log"
"$server" --bind 127.0.0.1 --port "$replica" --save '' --appendonly no --dir "$directory" \
    --replicaof 127.0.0.1 "$primary" --daemonize yes --logfile "$directory/node-$replica.log"

for port in "${sentinels[@]}"; do
    cat > "$directory/sentinel-$port.conf" <<EOF
bind 127.0.0.1
port $port
daemonize yes
logfile "$directory/sentinel-$port.log"
dir "$directory"
sentinel monitor $service 127.0.0.1 $primary 2
sentinel down-after-milliseconds $service 1000
sentinel failover-timeout $service 5000
sentinel parallel-syncs $service 1
EOF
    "$server" "$directory/sentinel-$port.conf" --sentinel
done

# A Sentinel learns of the replica from the primary's INFO and of the other
# Sentinels from their hello messages, sent every 2 s.
for port in "${sentinels[@]}"; do
    for _ in $(seq 1 60); do
        state="$("$cli" -p "$port" SENTINEL MASTER "$service" 2> /dev/null | paste - - | tr '\t' '=' || true)"
        if grep -qx 'num-slaves=1' <<< "$state" && grep -qx 'num-other-sentinels=2' <<< "$state"; then
            continue 2
        fi
        sleep 0.5
    done
    echo "Sentinel $port does not see the replica and the other Sentinels of $service" >&2
    exit 1
done

echo "Sentinel group $service: primary $primary, replica $replica, Sentinels ${sentinels[*]}"
