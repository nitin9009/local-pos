#!/usr/bin/env bash
# Exercises deploy/remote.sh on Linux (CI job "Deploy scripts") with a stub PHP
# and a throwaway app root. Real symlinks are needed, so it does not run in
# Git Bash on Windows without Developer Mode.
#
# Usage: deploy/tests/remote-test.sh deploy/remote.sh
# The checks are single-quoted on purpose: check() evaluates them later.
# Variables used only inside those strings look unused to ShellCheck (SC2034).
# shellcheck disable=SC2016,SC2034
set -uo pipefail

SCRIPT="$1"
HTACCESS="$(dirname "$SCRIPT")/counter-updates.htaccess"
WORK="$(mktemp -d)"
export LOCALPOS_APP_ROOT="$WORK/app"
export HOME="$WORK/home"
# Every artisan command the stub runs is appended here, one per line.
export STUB_ARTISAN_LOG="$WORK/artisan.log"
mkdir -p "$HOME" "$LOCALPOS_APP_ROOT/shared" "$LOCALPOS_APP_ROOT/uploads"

# Stub PHP: version from STUB_PHP_ID, all extensions present; artisan logs its
# command to STUB_ARTISAN_LOG and fails when it is STUB_ARTISAN_FAIL.
cat > "$WORK/php" <<'PHP'
#!/usr/bin/env bash
id="${STUB_PHP_ID:-80422}"
case "$1" in
  -r)
    case "$2" in
      *PHP_VERSION_ID*) echo -n "$id" ;;
      *PHP_VERSION*) echo -n "8.4.stub" ;;
      *exit*) exit 0 ;;
    esac ;;
  -m) printf '%s\n' '[PHP Modules]' bcmath ctype curl dom fileinfo filter hash intl mbstring openssl pcre PDO pdo_pgsql session tokenizer xml ;;
  vendor/composer/platform_check.php) exit "${STUB_PLATFORM_EXIT:-0}" ;;
  artisan)
    shift
    echo "$1" >> "$STUB_ARTISAN_LOG"
    echo "    artisan $* (in $(basename "$PWD"))"
    if [[ "$1" == "${STUB_ARTISAN_FAIL:-}" ]]; then exit 1; fi ;;
esac
PHP
chmod +x "$WORK/php"
echo "PHP_BIN=$WORK/php" > "$LOCALPOS_APP_ROOT/shared/deploy.env"
printf 'APP_KEY=x\nDB_OWNER_USERNAME=adaptiv1_posown\n' > "$LOCALPOS_APP_ROOT/shared/.env"

make_release() { # sha [path-to-leave-out] -> uploads/<sha>.tar.gz, prints checksum
  local sha="$1" omit="${2:-}" src="$WORK/src-$1"
  rm -rf "$src"
  mkdir -p "$src/public/build" "$src/vendor/composer" "$src/storage/logs" "$src/bootstrap/cache" \
    "$src/config" "$src/routes" "$src/resources/views" "$src/lang/hi" "$src/database/data/hsn" "$src/deploy"
  echo "$sha" > "$src/REVISION"
  echo '<?php' > "$src/vendor/composer/platform_check.php"
  touch "$src/artisan" "$src/composer.json" "$src/vendor/autoload.php" "$src/bootstrap/app.php" \
    "$src/config/app.php" "$src/config/permissions.php" "$src/routes/web.php" "$src/routes/api.php" "$src/public/index.php" \
    "$src/public/build/manifest.json" "$src/resources/views/app.blade.php" "$src/lang/hi.json" \
    "$src/lang/hi/auth.php" "$src/lang/hi/passwords.php" "$src/lang/hi/validation.php" \
    "$src/database/data/hsn/HSN_MSTR.csv" "$src/database/data/hsn/SAC_MSTR.csv"
  cp "$HTACCESS" "$src/deploy/counter-updates.htaccess"
  [[ -z "$omit" ]] || rm -rf "${src:?}/$omit"
  tar -czf "$LOCALPOS_APP_ROOT/uploads/$sha.tar.gz" -C "$src" .
  sha256sum "$LOCALPOS_APP_ROOT/uploads/$sha.tar.gz" | cut -d' ' -f1
}
sha_of() { printf '%040d' "$1" | tr '0123456789' 'abcdef0123'; }
run() { bash "$SCRIPT" "$@"; }
check() { if eval "$2"; then echo "PASS  $1"; else echo "FAIL  $1"; FAILED=1; fi; }
FAILED=0

A=$(sha_of 1); B=$(sha_of 2)

echo "== 0. host constraints (CageFS)"
if [[ -e /dev/fd ]]; then
    echo "      running WITH /dev/fd (CI also runs this without it)"
else
    echo "      running WITHOUT /dev/fd, as on the host"
fi
check "remote.sh uses no process substitution <(...) or >(...)" \
    '! grep -vE "^[[:space:]]*#" "$SCRIPT" | grep -qE "<\(|>\("'

echo "== 1. first deploy of A"
sum=$(make_release "$A"); run prepare "$A" "$sum" && run activate "$A"
artisan_order="$(tr '\n' ' ' < "$STUB_ARTISAN_LOG")"
check "prepare runs migrate, the HSN import, enforce, check, the pepper check, permissions:sync, then optimize; activate restarts workers and repairs (ADR 0016, 0018, 0021, 0023, 0026)" \
    '[[ "$artisan_order" == "migrate hsn:import db:privileges:enforce db:privileges:check pins:pepper-check permissions:sync optimize queue:restart db:privileges:check " ]]'
check "current is A" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $A ]]'
check "no previous yet" '[[ ! -e $LOCALPOS_APP_ROOT/previous ]]'
check "storage linked to shared" '[[ $(readlink $LOCALPOS_APP_ROOT/releases/$A/storage) == $LOCALPOS_APP_ROOT/shared/storage ]]'
check ".env linked to shared" '[[ $(readlink $LOCALPOS_APP_ROOT/releases/$A/.env) == $LOCALPOS_APP_ROOT/shared/.env ]]'
check "public/storage link" '[[ $(readlink $LOCALPOS_APP_ROOT/releases/$A/public/storage) == ../storage/app/public ]]'
check "archive removed" '[[ ! -e $LOCALPOS_APP_ROOT/uploads/$A.tar.gz ]]'
UPDATES="$LOCALPOS_APP_ROOT/shared/counter-updates"
check "counter-updates made in shared, mode 755 (ADR 0047 §10)" '[[ -d $UPDATES && $(stat -c %a $UPDATES) == 755 ]]'
check "public/counter-updates linked to it" '[[ $(readlink $LOCALPOS_APP_ROOT/releases/$A/public/counter-updates) == $UPDATES ]]'
check "its .htaccess is the repository's, mode 644" 'cmp -s $HTACCESS $UPDATES/.htaccess && [[ $(stat -c %a $UPDATES/.htaccess) == 644 ]]'
check "the storage link is unchanged" '[[ $(readlink $LOCALPOS_APP_ROOT/releases/$A/public/storage) == ../storage/app/public ]]'
# Uploaded by hand between deploys, and a hand-edited .htaccess.
echo '{"version":"0.1.0"}' > "$UPDATES/latest.json"
echo 'installer' > "$UPDATES/Local POS Counter_0.1.0_x64-setup.exe"
chmod 750 "$UPDATES"
echo 'Options +Indexes' > "$UPDATES/.htaccess"
check "OPcache refresh file touched" '[[ -f $HOME/.lsphp_restart.txt ]]'

echo "== 2. deploy B"
sum=$(make_release "$B"); run prepare "$B" "$sum" && run activate "$B"
check "current is B" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $B ]]'
check "previous is A" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/previous)) == $A ]]'
check "links are relative" '[[ $(readlink $LOCALPOS_APP_ROOT/current) == releases/$B ]]'
check "uploaded update files survive a deploy" '[[ $(cat $UPDATES/latest.json) == "{\"version\":\"0.1.0\"}" && -f "$UPDATES/Local POS Counter_0.1.0_x64-setup.exe" ]]'
check "an existing folder keeps its mode" '[[ $(stat -c %a $UPDATES) == 750 ]]'
check "the .htaccess is put back from the release" 'cmp -s $HTACCESS $UPDATES/.htaccess'
check "B links the same folder" '[[ $(readlink $LOCALPOS_APP_ROOT/releases/$B/public/counter-updates) == $UPDATES ]]'
chmod 755 "$UPDATES"

echo "== 3. rollback to previous"
run rollback
check "current is A after rollback" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $A ]]'
check "previous is B after rollback" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/previous)) == $B ]]'
check "update files survive a rollback" '[[ -f $UPDATES/latest.json && -f "$UPDATES/Local POS Counter_0.1.0_x64-setup.exe" ]]'
echo "== 4. rollback to explicit B"
run rollback "$B"
check "current is B again" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $B ]]'
status_output="$(run status)"
expected_status="$(printf 'current=%s\nprevious=%s' "$B" "$A")"
check "status prints both" '[[ "$status_output" == "$expected_status" ]]'

echo "== 5. bad checksum is rejected"
C=$(sha_of 3); make_release "$C" >/dev/null
check "prepare fails" '! run prepare "$C" "$(printf "%064d" 0)" 2>/dev/null'
check "current unchanged" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $B ]]'

echo "== 6. PHP below 8.3 is rejected"
sum=$(sha256sum "$LOCALPOS_APP_ROOT/uploads/$C.tar.gz" | cut -d' ' -f1)
check "prepare fails on PHP 8.2" '! STUB_PHP_ID=80212 run prepare "$C" "$sum" 2>/dev/null'
check "release minimum (platform check) enforced" '! STUB_PLATFORM_EXIT=1 run prepare "$C" "$sum" 2>/dev/null'

echo "== 6b. a failed privilege check stops the release before it goes live"
sum=$(make_release "$C")
check "prepare fails when db:privileges:check fails" '! STUB_ARTISAN_FAIL=db:privileges:check run prepare "$C" "$sum" 2>/dev/null'
check "current unchanged after the failed check" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $B ]]'

echo "== 6b2. a failed PIN pepper check stops the release before it goes live (ADR 0023)"
sum=$(make_release "$C")
check "prepare fails when pins:pepper-check fails" '! STUB_ARTISAN_FAIL=pins:pepper-check run prepare "$C" "$sum" 2>/dev/null'
check "current unchanged after the failed pepper check" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $B ]]'

echo "== 6b3. a failed HSN/SAC import stops the release before it goes live (ADR 0026)"
sum=$(make_release "$C")
check "prepare fails when hsn:import fails" '! STUB_ARTISAN_FAIL=hsn:import run prepare "$C" "$sum" 2>/dev/null'
check "current unchanged after the failed import" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $B ]]'
check "a release without the bundled master never goes live" 'sum=$(make_release "$C" database/data/hsn/SAC_MSTR.csv); out=$(run prepare "$C" "$sum" 2>&1); grep -q "missing: .*database/data/hsn/SAC_MSTR.csv" <<< "$out"'

echo "== 6c. a release without its Hindi never goes live (ADR 0019)"
sum=$(make_release "$C" lang/hi)
check "prepare fails when lang/hi is missing" '! run prepare "$C" "$sum" 2>/dev/null'
check "the error names the missing path" 'sum=$(make_release "$C" lang/hi); out=$(run prepare "$C" "$sum" 2>&1); grep -q "missing: .*lang/hi/auth.php" <<< "$out"'
sum=$(make_release "$C" public/build/manifest.json)
check "prepare fails without built assets" '! run prepare "$C" "$sum" 2>/dev/null'
check "current unchanged after the failed checks" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $B ]]'
check "a release without the counter-updates .htaccess never goes live" 'sum=$(make_release "$C" deploy/counter-updates.htaccess); out=$(run prepare "$C" "$sum" 2>&1); grep -q "missing: .*deploy/counter-updates.htaccess" <<< "$out"'
check "verify-release passes on a complete release" 'run verify-release "$LOCALPOS_APP_ROOT/releases/$B" >/dev/null'

echo "== 7. missing owner user is rejected"
cp "$LOCALPOS_APP_ROOT/shared/.env" "$WORK/env.bak"; echo 'APP_KEY=x' > "$LOCALPOS_APP_ROOT/shared/.env"
sum=$(make_release "$C")
check "prepare fails without DB_OWNER_USERNAME" '! run prepare "$C" "$sum" 2>/dev/null'
cp "$WORK/env.bak" "$LOCALPOS_APP_ROOT/shared/.env"

echo "== 8. redeploying the live SHA is a no-op"
sum=$(make_release "$B")
run prepare "$B" "$sum" && run activate "$B"
check "B still live" '[[ $(basename $(readlink $LOCALPOS_APP_ROOT/current)) == $B ]]'

echo "== 9. prune keeps 5 newest plus current and previous"
for n in 4 5 6 7 8 9; do S=$(sha_of $n); sum=$(make_release "$S"); run prepare "$S" "$sum" >/dev/null; sleep 1; done
run rollback "$A" >/dev/null   # current=A (oldest), previous=B
mkdir -p "$LOCALPOS_APP_ROOT/releases/not-a-release"
run prune
count=$(find "$LOCALPOS_APP_ROOT/releases" -mindepth 1 -maxdepth 1 -type d -regextype posix-extended -regex '.*/[0-9a-f]{40}' | wc -l)
check "7 SHA releases remain (5 newest + current A + previous B)" '[[ $count == 7 ]]'
check "current A kept" '[[ -d $LOCALPOS_APP_ROOT/releases/$A ]]'
check "previous B kept" '[[ -d $LOCALPOS_APP_ROOT/releases/$B ]]'
check "unknown directory never deleted" '[[ -d $LOCALPOS_APP_ROOT/releases/not-a-release ]]'
check "update files survive a prune" '[[ $(ls -A $UPDATES | LC_ALL=C sort | tr "\n" " ") == ".htaccess Local POS Counter_0.1.0_x64-setup.exe latest.json " ]]'

echo "== 10. usage error"
check "unknown command fails" '! run nonsense 2>/dev/null'

rm -rf "$WORK"
exit $FAILED
