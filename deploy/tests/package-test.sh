#!/usr/bin/env bash
# Checks what deploy/package.sh puts in a release (CI job "Deploy scripts",
# ADR 0013, ADR 0044): the staging test device's key and state
# (storage/app/sync-test) are never packaged, nor is storage/ at all, while
# sync:test-device's scenarios are.
#
# Usage: deploy/tests/package-test.sh deploy/package.sh
set -uo pipefail

SCRIPT="$1"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
server="$WORK/server"
failures=0

check() {
    if eval "$2"; then
        echo "PASS  $1"
    else
        echo "FAIL  $1"
        failures=$((failures + 1))
    fi
}

# A stand-in server directory with everything package.sh names, a test
# device's key where sync:test-device keeps it, and one under a path the
# archive does include.
for dir in app bootstrap/cache config database lang public resources/views resources/sync-scenarios routes vendor storage/app/sync-test/0190a000-0000-7000-8000-000000000001; do
    mkdir -p "$server/$dir"
done
for file in artisan composer.json composer.lock app/App.php resources/sync-scenarios/plain-bills.json; do
    echo 'stand-in' > "$server/$file"
done
echo 'PRIVATE KEY' > "$server/storage/app/sync-test/0190a000-0000-7000-8000-000000000001/key.pem"
echo '{}' > "$server/storage/app/sync-test/0190a000-0000-7000-8000-000000000001/state.json"

bash "$SCRIPT" "$server" deadbeef "$WORK/release.tar.gz" > /dev/null
listing="$(tar -tzf "$WORK/release.tar.gz")"

check 'the archive is built' '[[ -n "$listing" ]]'
check 'no test device key or state in the archive' '! grep -qE "(^|/)sync-test(/|$)|key\.pem" <<< "$listing"'
check 'no storage/ in the archive' '! grep -qE "^(\./)?storage/" <<< "$listing"'
check 'the scenarios are in the archive' 'grep -qE "^(\./)?resources/sync-scenarios/plain-bills\.json$" <<< "$listing"'

if ((failures > 0)); then
    echo "$failures check(s) failed"
    exit 1
fi

echo 'All package checks passed'
