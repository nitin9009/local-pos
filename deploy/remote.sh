#!/usr/bin/env bash
# Server-side release steps for Local POS on the cPanel host (ADR 0013).
#
# The deploy workflow streams this file over SSH, so nothing has to be
# installed on the server first:
#   ssh <host> "bash -s -- <command> [args]" < deploy/remote.sh
#
# Commands:
#   prepare  <sha> <sha256>  check PHP, unpack the uploaded archive, link the
#                            shared .env and storage, migrate as the owner
#                            user, import the HSN/SAC master if it changed,
#                            cache config/routes/views
#   activate <sha>           point `current` at the release (atomic) and
#                            remember the old one as `previous`
#   rollback [<sha>]         point `current` back at `previous`, or at <sha>
#   prune                    delete releases beyond the newest 5; never
#                            `current` or `previous` (standing approval, ADR 0013)
#   status                   print the current and previous release SHAs
#   verify-release <dir>     fail unless <dir> holds every required path
#                            (prepare runs it; so does CI on the archive)
#   health <sha> <host> [ip]  the gating health check, from the server itself:
#                            /up must report ok, this SHA and database ok
#
# Layout under $APP_ROOT (default ~/apps/local-pos):
#   releases/<sha>/   one directory per release; its public/ is served
#   current           symlink -> releases/<sha>   (document root: current/public)
#   previous          symlink -> releases/<sha>
#   shared/.env       the only .env, never in git
#   shared/storage/   logs, sessions, uploads: kept across releases
#   shared/counter-updates/  the counter app's update files (ADR 0047 §10),
#                     served as public/counter-updates; uploaded by hand,
#                     never emptied, moved or deleted by this script
#   shared/deploy.env optional settings, e.g. PHP_BIN=/opt/alt/php84/usr/bin/php
#   uploads/          archives waiting to be unpacked

set -Eeuo pipefail

# Host constraint (CageFS): there is no /dev/fd, so never use process
# substitution, `<(...)` or `>(...)`. Pipes, here-strings and temp files work.
# deploy/tests/remote-test.sh enforces this, and CI runs it without /dev/fd.

APP_ROOT="${LOCALPOS_APP_ROOT:-$HOME/apps/local-pos}"
RELEASES="$APP_ROOT/releases"
SHARED="$APP_ROOT/shared"
UPLOADS="$APP_ROOT/uploads"
KEEP_RELEASES=5
# Nitin's floor (24 Nov 2026). Each release also enforces its own, higher,
# minimum through Composer's platform check (8.4.1 at the time of writing).
MIN_PHP_VERSION_ID=80300
REQUIRED_EXTENSIONS=(bcmath ctype curl dom fileinfo filter hash intl mbstring openssl pcre pdo pdo_pgsql session tokenizer xml)
# Paths every release must contain (deploy/package.sh). Checked before a
# release can go live, and by CI on the packaged archive. lang/hi: without
# it every Hindi string silently falls back to English (ADR 0019).
REQUIRED_RELEASE_PATHS=(
    REVISION artisan composer.json
    vendor/autoload.php bootstrap/app.php config/app.php config/permissions.php routes/web.php routes/api.php
    public/index.php public/build/manifest.json resources/views/app.blade.php
    lang/hi.json lang/hi/auth.php lang/hi/passwords.php lang/hi/validation.php
    database/data/hsn/HSN_MSTR.csv database/data/hsn/SAC_MSTR.csv
    deploy/counter-updates.htaccess
)

log() { printf '[deploy] %s\n' "$*"; }
die() { printf '[deploy] ERROR: %s\n' "$*" >&2; exit 1; }

is_sha() { [[ "${1:-}" =~ ^[0-9a-f]{40}$ ]]; }

# Name (SHA) of the release a symlink points at, or empty.
link_target() {
    local link="$APP_ROOT/$1"
    [[ -L "$link" ]] || return 0
    basename "$(readlink "$link")"
}

# Atomically point $APP_ROOT/<name> at releases/<sha>.
point() {
    local name="$1" sha="$2"
    ln -sfn "releases/$sha" "$APP_ROOT/.$name.next"
    mv -Tf "$APP_ROOT/.$name.next" "$APP_ROOT/$name"
}

take_lock() {
    mkdir -p "$APP_ROOT"
    if command -v flock >/dev/null 2>&1; then
        exec 9>"$APP_ROOT/.deploy.lock"
        flock -n 9 || die "another deploy or rollback is running"
    fi
}

# The PHP CLI binary: shared/deploy.env PHP_BIN; else /usr/local/bin/php,
# which follows the account's "Select PHP Version" and so matches the
# website; else the pinned 8.4 paths; else `php` on PATH.
resolve_php() {
    local configured=""
    if [[ -f "$SHARED/deploy.env" ]]; then
        configured="$(sed -n 's/^PHP_BIN=//p' "$SHARED/deploy.env" | tail -n 1)"
    fi
    local candidate
    for candidate in "$configured" /usr/local/bin/php /opt/alt/php84/usr/bin/php /opt/cpanel/ea-php84/root/usr/bin/php "$(command -v php || true)"; do
        if [[ -n "$candidate" && -x "$candidate" ]]; then
            printf '%s' "$candidate"
            return 0
        fi
    done
    die "no PHP CLI found; set PHP_BIN in $SHARED/deploy.env"
}

check_php() {
    local php="$1" version_id version missing=()
    version_id="$("$php" -r 'echo PHP_VERSION_ID;')"
    version="$("$php" -r 'echo PHP_VERSION;')"
    if (( version_id < MIN_PHP_VERSION_ID )); then
        die "PHP $version at $php is below 8.3. Set the site and PHP_BIN to PHP 8.4."
    fi

    local modules ext
    modules="$("$php" -m | tr '[:upper:]' '[:lower:]')"
    for ext in "${REQUIRED_EXTENSIONS[@]}"; do
        grep -qx "$ext" <<<"$modules" || missing+=("$ext")
    done
    if (( ${#missing[@]} > 0 )); then
        die "PHP $version at $php is missing extensions: ${missing[*]}"
    fi

    if ! "$php" -r 'exit(function_exists("proc_open") && function_exists("exec") ? 0 : 1);'; then
        log "WARNING: proc_open or exec is disabled; the scheduler can't run the queue worker in the background (ADR 0003)"
    fi
    log "PHP $version at $php"
}

ensure_shared() {
    [[ -f "$SHARED/.env" ]] || die "$SHARED/.env is missing (docs/runbooks/deploy.md, first-time setup)"
    grep -qE '^DB_OWNER_USERNAME=.+' "$SHARED/.env" \
        || die "DB_OWNER_USERNAME is not set in $SHARED/.env; migrations must run as the owner (ADR 0006)"
    local dir
    for dir in app/public framework/cache/data framework/sessions framework/views logs; do
        mkdir -p "$SHARED/storage/$dir"
    done
}

cmd_prepare() {
    local sha="${1:-}" checksum="${2:-}"
    is_sha "$sha" || die "prepare: expected a 40-character commit SHA"
    [[ "$checksum" =~ ^[0-9a-f]{64}$ ]] || die "prepare: expected a SHA-256 checksum"

    local archive="$UPLOADS/$sha.tar.gz" release="$RELEASES/$sha"
    [[ -f "$archive" ]] || die "uploaded archive $archive not found"
    printf '%s  %s\n' "$checksum" "$archive" | sha256sum -c --status \
        || die "checksum mismatch for $archive; the upload is incomplete or altered"

    ensure_shared
    local php
    php="$(resolve_php)"
    check_php "$php"

    if [[ "$(link_target current)" == "$sha" ]]; then
        log "release $sha is already live; nothing to prepare"
        rm -f "$archive"
        return 0
    fi

    # A directory for this SHA that isn't live is a leftover from a failed
    # attempt at the same commit; it is replaced, never reused.
    rm -rf "$release"
    mkdir -p "$release"
    tar -xzf "$archive" -C "$release" --no-same-owner
    rm -f "$archive"
    touch "$release"

    [[ "$(cat "$release/REVISION" 2>/dev/null)" == "$sha" ]] \
        || die "REVISION in the archive doesn't match $sha"

    cmd_verify_release "$release"

    rm -rf "$release/storage"
    ln -s "$SHARED/storage" "$release/storage"
    ln -sfn "$SHARED/.env" "$release/.env"
    ln -sfn ../storage/app/public "$release/public/storage"
    link_counter_updates "$release"
    mkdir -p "$release/bootstrap/cache"

    # Composer's platform check: the release's own minimum PHP version.
    (cd "$release" && "$php" vendor/composer/platform_check.php) \
        || die "this release needs a newer PHP than $("$php" -r 'echo PHP_VERSION;') (see the message above)"

    log "migrating as the owner user"
    (cd "$release" && "$php" artisan migrate --database=pgsql_owner --force --no-interaction)

    # The bundled HSN/SAC master (ADR 0026, server/database/data/hsn), as the
    # owner. Skipped, writing nothing, when the last import used the same
    # files; a failure stops the release like a failed migration.
    log "importing the HSN/SAC master if it changed"
    (cd "$release" && "$php" artisan hsn:import database/data/hsn/HSN_MSTR.csv database/data/hsn/SAC_MSTR.csv --if-changed --no-interaction) \
        || die "hsn:import failed; release not activated (ADR 0026, docs/runbooks/hsn-import.md)"

    # cPanel can re-grant ALL to its per-database group role at any time, and
    # the runtime user inherits it (ADR 0016). Revoke, then refuse to go live
    # unless the runtime user's effective rights match the pinned matrix.
    log "revoking the cPanel group role's grants"
    (cd "$release" && "$php" artisan db:privileges:enforce --no-interaction)

    log "checking the runtime user's effective privileges"
    (cd "$release" && "$php" artisan db:privileges:check --no-interaction) \
        || die "the runtime user's database privileges don't match the matrix; release not activated (ADR 0016)"

    # Cashier PIN peppers (ADR 0023): the current one is set, long enough, and
    # every recorded version still matches. A lost or mistyped pepper would
    # silently invalidate every PIN; stop here instead.
    log "checking the PIN peppers"
    (cd "$release" && "$php" artisan pins:pepper-check --no-interaction) \
        || die "the PIN pepper check failed; release not activated (ADR 0023, docs/runbooks/deploy.md)"

    # The permission catalogue comes from config/permissions.php; system roles
    # missing from any tenant are installed (ADR 0018). Idempotent.
    log "syncing the permission catalogue"
    (cd "$release" && "$php" artisan permissions:sync --no-interaction) \
        || die "permissions:sync failed; release not activated (ADR 0018)"

    log "caching configuration, routes, events and views"
    (cd "$release" && "$php" artisan optimize --no-interaction)

    log "prepared $sha"
}

cmd_activate() {
    local sha="${1:-}"
    is_sha "$sha" || die "activate: expected a 40-character commit SHA"
    [[ -d "$RELEASES/$sha" ]] || die "release $sha has not been prepared"

    local old
    old="$(link_target current)"
    if [[ "$old" == "$sha" ]]; then
        log "release $sha is already live"
        return 0
    fi

    point current "$sha"
    if [[ -n "$old" ]]; then
        point previous "$old"
    fi
    refresh_php
    restart_workers
    repair_privileges
    log "live: $sha (previous: ${old:-none})"
}

cmd_rollback() {
    local target="${1:-}" old
    old="$(link_target current)"
    if [[ -z "$target" ]]; then
        target="$(link_target previous)"
        [[ -n "$target" ]] || die "no previous release is recorded; pass a release SHA"
    fi
    is_sha "$target" || die "rollback: expected a 40-character commit SHA"
    [[ -d "$RELEASES/$target" ]] || die "release $target is not on the server"
    [[ "$target" != "$old" ]] || { log "release $target is already live"; return 0; }

    point current "$target"
    if [[ -n "$old" ]]; then
        # Remember the release we left, so a second rollback goes forward again.
        point previous "$old"
    fi
    refresh_php
    restart_workers
    repair_privileges
    log "rolled back: live $target (was ${old:-none}). Migrations are not reversed (expand/contract, CLAUDE.md)."
}

cmd_prune() {
    local current previous kept=0 name
    current="$(link_target current)"
    previous="$(link_target previous)"
    [[ -d "$RELEASES" ]] || return 0

    # Newest first. Only 40-character SHA directories are ever considered,
    # so nothing the deploy didn't create can be deleted.
    #
    # A plain pipeline, never process substitution (`< <(...)`): that needs
    # /dev/fd, which CageFS on the host doesn't provide. The loop runs in a
    # subshell, which is fine because nothing outside it uses `kept`.
    find "$RELEASES" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %f\n' \
        | sort -rn \
        | cut -d' ' -f2 \
        | while IFS= read -r name; do
            is_sha "$name" || continue
            if (( kept < KEEP_RELEASES )) || [[ "$name" == "$current" || "$name" == "$previous" ]]; then
                kept=$((kept + 1))
                continue
            fi
            log "pruning release $name"
            rm -rf "${RELEASES:?}/$name"
        done
}

cmd_status() {
    printf 'current=%s\n' "$(link_target current)"
    printf 'previous=%s\n' "$(link_target previous)"
}

# LiteSpeed restarts the account's detached PHP processes, and so clears
# OPcache, when this file is touched. It does nothing on other servers.
refresh_php() {
    touch "$HOME/.lsphp_restart.txt"
}

# Ask running queue workers to exit after their current job, so the next
# minute's worker starts on the new code.
restart_workers() {
    local php
    php="$(resolve_php)"
    (cd "$APP_ROOT/current" && "$php" artisan queue:restart --no-interaction) \
        || log "WARNING: queue:restart failed; workers pick up new code within a minute anyway"
}

# The scheduler's 5-minute repair runs from `current`. Between `prepare` and
# the switch, that was the previous release, which doesn't know this schema's
# triggers (ADR 0021 amendment). Run the live release's repair at once, so a
# guard the old repair touched is back now, not in up to 5 minutes.
repair_privileges() {
    local php
    php="$(resolve_php)"
    (cd "$APP_ROOT/current" && "$php" artisan db:privileges:check --repair --no-interaction) \
        || log "WARNING: db:privileges:check --repair failed after the switch; see the CRITICAL log line for the fix"
}

# Is the /up response in <file> healthy for <sha>? Laravel returns compact
# JSON, so plain pattern matching is enough: the host may not have jq.
health_ok() {
    local body sha="$2"
    body="$(head -c 2000 "$1" 2>/dev/null || true)"
    [[ "$body" == *'"status":"ok"'* && "$body" == *"\"release\":\"$sha\""* && "$body" == *'"database":"ok"'* ]]
}

# The first 200 bytes of a response, on one line, for the log.
body_snippet() {
    head -c 200 "$1" 2>/dev/null | tr '\r\n\t' '   ' || true
}

# The gating health check (ADR 0013): GET https://<host>/up from the server
# itself, so nothing in front of LiteSpeed (Imunify360 greylisting cloud
# IPs, for one) can block it. --resolve keeps TLS and the virtual host
# exact. The fallback IP is tried only when the loopback gives no HTTP
# answer at all.
cmd_health() {
    local sha="${1:-}" host="${2:-}" fallback="${3:-}" attempts="${4:-24}" delay="${5:-5}"
    [[ "$fallback" == "-" ]] && fallback=""
    is_sha "$sha" || die "health: expected a 40-character commit SHA"
    [[ "$host" =~ ^[a-z0-9.-]+$ ]] || die "health: expected a host name"
    [[ -z "$fallback" || "$fallback" =~ ^[0-9.]+$ ]] || die "health: the fallback must be an IPv4 address"
    [[ "$attempts" =~ ^[0-9]+$ && "$delay" =~ ^[0-9]+$ ]] || die "health: attempts and delay must be whole numbers"
    command -v curl >/dev/null || die "health: curl is not available on the server"

    local body code i ip ips=(127.0.0.1)
    [[ -n "$fallback" ]] && ips+=("$fallback")
    body="$(mktemp)"

    for ((i = 1; i <= attempts; i++)); do
        for ip in "${ips[@]}"; do
            : > "$body"
            code="$(curl -sS --max-time 5 -o "$body" -w '%{http_code}' -H 'Cache-Control: no-cache' \
                --resolve "$host:443:$ip" "https://$host/up" 2>/dev/null || true)"

            if health_ok "$body" "$sha"; then
                log "healthy via $ip: release $sha, database ok (attempt $i)"
                rm -f "$body"
                return 0
            fi

            log "attempt $i/$attempts via $ip: HTTP ${code:-000}: $(body_snippet "$body")"
            # An HTTP answer, even a bad one, means the server was reached:
            # the fallback address would say the same.
            [[ "${code:-000}" != "000" ]] && break
        done
        (( i < attempts )) && sleep "$delay"
    done

    rm -f "$body"
    die "release $sha is not healthy on https://$host/up (checked from the server)"
}

# The counter app's update files (ADR 0047 §10). The shared folder is made
# once (755) and never emptied: only its .htaccess is replaced, from the
# release, on every deploy. The release serves it as public/counter-updates.
link_counter_updates() {
    local release="$1" folder="$SHARED/counter-updates"
    if [[ ! -d "$folder" ]]; then
        mkdir -m 755 "$folder"
        log "created $folder"
    fi
    cp "$release/deploy/counter-updates.htaccess" "$folder/.htaccess"
    chmod 644 "$folder/.htaccess"
    ln -sfn "$folder" "$release/public/counter-updates"
}

# Fails unless <dir> holds every path a release needs. Used by prepare,
# before anything can go live, and by CI on the packaged archive.
cmd_verify_release() {
    local dir="${1:-}" path missing=()
    [[ -d "$dir" ]] || die "verify-release: $dir is not a directory"

    for path in "${REQUIRED_RELEASE_PATHS[@]}"; do
        [[ -e "$dir/$path" ]] || missing+=("$path")
    done

    (( ${#missing[@]} == 0 )) \
        || die "the release is missing: ${missing[*]} (deploy/package.sh); release not activated"
    log "release contents verified (${#REQUIRED_RELEASE_PATHS[@]} required paths)"
}

main() {
    local command="${1:-}"
    shift || true
    case "$command" in
        prepare)  take_lock; cmd_prepare "$@" ;;
        activate) take_lock; cmd_activate "$@" ;;
        rollback) take_lock; cmd_rollback "$@" ;;
        prune)    take_lock; cmd_prune ;;
        status)   cmd_status ;;
        verify-release) cmd_verify_release "$@" ;;
        health)   cmd_health "$@" ;;
        *) die "usage: remote.sh prepare <sha> <sha256> | activate <sha> | rollback [<sha>] | prune | status | verify-release <dir> | health <sha> <host> [fallback-ip]" ;;
    esac
}

main "$@"
