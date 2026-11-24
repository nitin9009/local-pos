#!/usr/bin/env bash
# Waits until GET <url> reports status "ok" and the expected release SHA.
#
# Runs on the GitHub runner, so it sees the site the way users do. Checking
# the SHA, not just HTTP 200, catches an old release still held in OPcache
# after the symlink switch (host check H5).
#
# Usage: deploy/healthcheck.sh <url> <expected-sha> [attempts] [delay-seconds]
set -Eeuo pipefail

url="${1:?usage: healthcheck.sh <url> <expected-sha> [attempts] [delay]}"
expected="${2:?usage: healthcheck.sh <url> <expected-sha> [attempts] [delay]}"
attempts="${3:-30}"
delay="${4:-5}"

for ((i = 1; i <= attempts; i++)); do
    body="$(curl -sS --max-time 10 -H 'Cache-Control: no-cache' "$url" 2>/dev/null || true)"
    status="$(jq -r '.status // empty' <<<"$body" 2>/dev/null || true)"
    release="$(jq -r '.release // empty' <<<"$body" 2>/dev/null || true)"
    database="$(jq -r '.database // empty' <<<"$body" 2>/dev/null || true)"

    if [[ "$status" == "ok" && "$release" == "$expected" ]]; then
        echo "healthy: release $release, database $database (attempt $i)"
        exit 0
    fi

    echo "attempt $i/$attempts: status=${status:-none} release=${release:-none} database=${database:-none}"
    sleep "$delay"
done

echo "unhealthy: $url did not report release $expected" >&2
exit 1
