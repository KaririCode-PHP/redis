#!/usr/bin/env bash
#
# Starts a cluster for the integration suite (SPEC-001 §16): three primaries,
# which share the 16384 slots, and a replica of each, all on 127.0.0.1. It
# returns once every node sees the six nodes, every slot served and every
# replica online. A node counts as failed after 2 s, so its replica takes
# over within a few seconds.
#
# Usage: tools/cluster/group.sh SERVER DIRECTORY PRIMARY_PORT PRIMARY_PORT PRIMARY_PORT REPLICA_PORT REPLICA_PORT REPLICA_PORT
#
# SERVER is a redis-server or valkey-server binary; its CLI, redis-cli or
# valkey-cli, must sit next to it. Each node also listens on its port plus
# 10000, for the other nodes. DIRECTORY, a new or empty one, receives a
# directory for each node: its log and its cluster state. Valkey nodes carry
# an availability zone, zone-a for the primaries and zone-b for the replicas;
# Redis has no such option. Redis 8.12 refuses to start a cluster node whose
# bus has no TLS unless told that only trusted hosts reach it, which holds
# on 127.0.0.1.
#
# A node that ends starts again after 15 s, as under a service manager, and
# joins its cluster as a replica: a test can shut a primary down, and the
# next one finds six nodes. The delay is longer than a failover, since a
# primary without a file on disk that came back at once would come back
# empty. To stop the cluster: kill $(cat DIRECTORY/*/keeper.pid)

set -euo pipefail

if [ "$#" -ne 8 ]; then
    echo "usage: $0 SERVER DIRECTORY PRIMARY_PORT PRIMARY_PORT PRIMARY_PORT REPLICA_PORT REPLICA_PORT REPLICA_PORT" >&2
    exit 2
fi

server="$1"
directory="$2"
shift 2
ports=("$@")
cli="$(dirname "$server")/$(basename "$server" -server)-cli"
first_slots=(0 5461 10923)
last_slots=(5460 10922 16383)

node() { # PORT WORD...
    local port="$1"
    shift
    "$cli" -h 127.0.0.1 -p "$port" "$@" 2> /dev/null | tr -d '\r'
}

wait_for() { # WHAT CONDITION...
    local what="$1"
    shift
    for _ in $(seq 1 120); do
        if "$@"; then
            return 0
        fi
        sleep 0.25
    done
    echo "$what: not within 30 s, see the logs under $directory" >&2
    exit 1
}

keep() { # PORT ZONE: runs a node, and runs it again 15 s after it ends
    local port="$1" home="$directory/$1" options=(--cluster-bus-port-protected-mode no)
    if [ "$(basename "$server")" = valkey-server ]; then
        options=(--availability-zone "$2")
    fi

    trap '' HUP
    trap 'kill "$running" 2> /dev/null; exit 0' TERM
    while true; do
        "$server" --bind 127.0.0.1 --port "$port" --save '' --appendonly no --dir "$home" --logfile "$home/node.log" \
            --cluster-enabled yes --cluster-config-file nodes.conf --cluster-node-timeout 2000 \
            --repl-diskless-sync-delay 0 --enable-debug-command local "${options[@]}" &
        running=$!
        wait "$running" || true
        sleep 15 &
        running=$!
        wait "$running" || true
    done
}

answers() { # PORT
    [ "$(node "$1" PING)" = PONG ]
}

knows() { # PORT COUNT: the node has met COUNT nodes, itself included
    [ "$(node "$1" CLUSTER NODES | grep -c -v handshake)" -eq "$2" ]
}

ready() { # PORT: six nodes, every slot served, and the health of each node known
    local info
    info="$(node "$1" CLUSTER INFO)"
    grep -qx 'cluster_state:ok' <<< "$info" && grep -qx 'cluster_slots_ok:16384' <<< "$info" \
        && [ "$(node "$1" CLUSTER SHARDS | grep -c -x online)" -eq 6 ]
}

for index in "${!ports[@]}"; do
    port="${ports[$index]}"
    mkdir -p "$directory/$port"
    keep "$port" "$([ "$index" -lt 3 ] && echo zone-a || echo zone-b)" > "$directory/$port/keeper.log" 2>&1 < /dev/null &
    echo "$!" > "$directory/$port/keeper.pid"
done

for port in "${ports[@]}"; do
    wait_for "node $port answers" answers "$port"
done

for index in 0 1 2; do
    node "${ports[$index]}" CLUSTER ADDSLOTSRANGE "${first_slots[$index]}" "${last_slots[$index]}" > /dev/null
done

for index in "${!ports[@]}"; do
    node "${ports[$index]}" CLUSTER SET-CONFIG-EPOCH "$((index + 1))" > /dev/null
done

for port in "${ports[@]:1}"; do
    node "${ports[0]}" CLUSTER MEET 127.0.0.1 "$port" > /dev/null
done

for port in "${ports[@]}"; do
    wait_for "node $port knows the other five" knows "$port" 6
done

for index in 0 1 2; do
    node "${ports[$((index + 3))]}" CLUSTER REPLICATE "$(node "${ports[$index]}" CLUSTER MYID)" > /dev/null
done

for port in "${ports[@]}"; do
    wait_for "node $port sees the cluster whole" ready "$port"
done

echo "Cluster in $directory: primaries ${ports[*]:0:3}, replicas ${ports[*]:3}"
