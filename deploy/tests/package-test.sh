#!/usr/bin/env bash
# Checks what deploy/package.sh puts in a release (CI job "Deploy scripts",
# ADR 0013, ADR 0044): the staging test device's key and state
# (storage/app/sync-test) are never packaged, nor is storage/ at all, nor a
# *.key.pem in resources/escrow, while sync:test-device's scenarios and the
# escrow public keys (ADR 0047 §7) are.
#
# Usage: deploy/tests/package-test.sh deploy/package.sh
set -uo pipefail

SCRIPT="$1"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
server="$WORK/server"
failures=0

# check <name> <command...>: runs the command, counting a failure.
check() {
    local name="$1"
    shift
    if "$@"; then
        echo "PASS  $name"
    else
        echo "FAIL  $name"
        failures=$((failures + 1))
    fi
}

# A stand-in server directory with everything package.sh names, a test
# device's key where sync:test-device keeps it, and one under a path the
# archive does include.
for dir in app bootstrap/cache config database lang public resources/escrow resources/views resources/sync-scenarios routes vendor storage/app/sync-test/0190a000-0000-7000-8000-000000000001; do
    mkdir -p "$server/$dir"
done
for file in artisan composer.json composer.lock app/App.php resources/sync-scenarios/plain-bills.json; do
    echo 'stand-in' > "$server/$file"
done
echo 'PRIVATE KEY' > "$server/storage/app/sync-test/0190a000-0000-7000-8000-000000000001/key.pem"
echo '{}' > "$server/storage/app/sync-test/0190a000-0000-7000-8000-000000000001/state.json"
echo 'PUBLIC KEY' > "$server/resources/escrow/escrow-v1.pub.pem"
echo 'PRIVATE KEY' > "$server/resources/escrow/escrow-v1.key.pem"

bash "$SCRIPT" "$server" deadbeef "$WORK/release.tar.gz" > /dev/null
listing="$(tar -tzf "$WORK/release.tar.gz")"

lacks() { ! grep -qE "$1" <<< "$listing"; }
has() { grep -qE "$1" <<< "$listing"; }

check 'the archive is built' test -n "$listing"
check 'no test device key or state in the archive' lacks '(^|/)sync-test(/|$)|key\.pem'
check 'no storage/ in the archive' lacks '^(\./)?storage/'
check 'the escrow public key is in the archive' has '^(\./)?resources/escrow/escrow-v1\.pub\.pem$'
check 'no escrow private key in the archive' lacks 'resources/escrow/.*\.key\.pem'
check 'the scenarios are in the archive' has '^(\./)?resources/sync-scenarios/plain-bills\.json$'
check "the update folder's .htaccess is in the archive" has '^deploy/counter-updates\.htaccess$'
check 'nothing else from deploy/ is in the archive' lacks '^deploy/(remote|package|health)'

if ((failures > 0)); then
    echo "$failures check(s) failed"
    exit 1
fi

echo 'All package checks passed'
