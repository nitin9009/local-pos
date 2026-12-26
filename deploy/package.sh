#!/usr/bin/env bash
# Packages a release archive from server/ (ADR 0013). The only definition of
# what a release contains: the deploy workflow and CI's release check both
# call it, through .github/actions/build-release.
#
# Expects production Composer dependencies and built assets already in place.
#
# Usage: deploy/package.sh <server-dir> <commit-sha> <archive-path>
set -Eeuo pipefail

server="${1:?server directory}"
sha="${2:?commit SHA}"
archive="${3:?archive path}"
repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

cd "$server"
echo "$sha" > REVISION

# storage/ and .env come from shared/ on the server, so the staging test
# device's key (storage/app/sync-test, ADR 0044) is never packaged; the
# exclude below holds even if storage/ is ever added. lang/ carries the Hindi
# (ADR 0019); without it every string falls back to English.
# resources/sync-scenarios carries sync:test-device's scenarios: no secrets.
# resources/escrow carries the escrow public keys (ADR 0047 §7); a private
# key's name (*.key.pem) is excluded even if one is ever put there.
# deploy/counter-updates.htaccess is copied into shared/counter-updates by
# remote.sh on every deploy (ADR 0047 §10).
tar -czf "$archive" \
    --exclude='public/hot' \
    --exclude='bootstrap/cache/config.php' \
    --exclude='bootstrap/cache/routes-*.php' \
    --exclude='storage/app/sync-test' \
    --exclude='resources/escrow/*.key.pem' \
    REVISION artisan composer.json composer.lock \
    app bootstrap config database lang public resources/escrow resources/sync-scenarios resources/views routes vendor \
    -C "$repo" deploy/counter-updates.htaccess

echo "packaged $(du -h "$archive" | cut -f1) for $sha"
