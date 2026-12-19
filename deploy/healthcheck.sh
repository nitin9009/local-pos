#!/usr/bin/env bash
# Waits until GET <url> reports status "ok", the expected release SHA and
# database "ok". Checking the SHA, not just HTTP 200, catches an old release
# still held in OPcache after the symlink switch (host check H5).
#
# Runs on the GitHub runner, so it sees the site as the public does. That is
# NOT the gate any more (ADR 0013): the host's firewall can greylist cloud
# runner IPs before LiteSpeed. deploy/health-gate.sh gates on the check run
# from the server and treats this one as a warning.
#
# Every failed attempt logs the HTTP code, content type and the first 200
# bytes of the body, so a block page is recognisable in the log. When the last
# answer was an HTML page with a script (a bot challenge, such as Imunify360's
# or LiteSpeed's, instead of /up's JSON), a line starting "challenged:" says so.
#
# Usage: deploy/healthcheck.sh <url> <expected-sha> [attempts] [delay-seconds]
set -Eeuo pipefail

url="${1:?usage: healthcheck.sh <url> <expected-sha> [attempts] [delay]}"
expected="${2:?usage: healthcheck.sh <url> <expected-sha> [attempts] [delay]}"
attempts="${3:-30}"
delay="${4:-5}"

body="$(mktemp)"
trap 'rm -f "$body"' EXIT

for ((i = 1; i <= attempts; i++)); do
    : > "$body"
    meta="$(curl -sS --max-time 10 -o "$body" -w '%{http_code} %{content_type}' -H 'Cache-Control: no-cache' "$url" 2>/dev/null || true)"
    code="${meta%% *}"
    type="${meta#* }"
    [[ "$type" == "$meta" ]] && type=""

    # Laravel returns compact JSON; pattern matching avoids needing jq.
    json="$(head -c 2000 "$body")"
    status="" release="" database=""
    [[ "$json" =~ \"status\":\"([a-z]+)\" ]] && status="${BASH_REMATCH[1]}"
    [[ "$json" =~ \"release\":\"([0-9a-f]+)\" ]] && release="${BASH_REMATCH[1]}"
    [[ "$json" =~ \"database\":\"([a-z]+)\" ]] && database="${BASH_REMATCH[1]}"

    if [[ "$status" == "ok" && "$release" == "$expected" && "$database" == "ok" ]]; then
        echo "healthy: release $release, database $database (attempt $i)"
        exit 0
    fi

    challenged=""
    [[ "$type" == text/html* ]] && grep -qi '<script' "$body" && challenged=1
    snippet="$(head -c 200 "$body" | tr '\r\n\t' '   ')"
    echo "attempt $i/$attempts: HTTP ${code:-000}, content-type ${type:-none}, status=${status:-none} release=${release:-none} database=${database:-none}, body: ${snippet:-(empty)}"
    (( i < attempts )) && sleep "$delay"
done

if [[ -n "$challenged" ]]; then
    echo "challenged: the host's bot protection answered instead of the app (an HTML page with a script, HTTP ${code:-000})" >&2
fi
echo "unhealthy: $url did not report release $expected (last: HTTP ${code:-000}, content-type ${type:-none}, body: ${snippet:-(empty)})" >&2
exit 1
