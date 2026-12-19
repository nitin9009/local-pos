#!/usr/bin/env bash
# Exercises the post-activation health check (ADR 0013) with stub curl and
# ssh: `remote.sh health` (the gate, run on the server) and
# deploy/health-gate.sh (gate plus a non-blocking public check).
#
# Usage: deploy/tests/health-test.sh
# The checks are single-quoted on purpose: check() evaluates them later, so
# the helper functions look unreachable to ShellCheck (SC2317).
# shellcheck disable=SC2016,SC2317
set -uo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
mkdir -p "$WORK/bin"
export PATH="$WORK/bin:$PATH"
export STUB_SHA="0123456789abcdef0123456789abcdef01234567"
export STUB_CURL_LOG="$WORK/curl.log"

# Stub curl. Which address was asked decides the answer:
#   --resolve <host>:443:127.0.0.1 -> STUB_LOOPBACK, another IP -> STUB_FALLBACK,
#   no --resolve (the runner)      -> STUB_PUBLIC
# Answers: ok | old (another release) | dbfail | refused | blocked (firewall page)
#          | challenge (a bot challenge: HTTP 200, HTML with a script)
cat > "$WORK/bin/curl" <<'CURL'
#!/usr/bin/env bash
out="" fmt="" resolve=""
while (( $# )); do
  case "$1" in
    -o) out="$2"; shift 2 ;;
    -w) fmt="$2"; shift 2 ;;
    --resolve) resolve="$2"; shift 2 ;;
    -H|--max-time) shift 2 ;;
    *) shift ;;
  esac
done
ip="${resolve##*:}"
if [[ -z "$resolve" ]]; then mode="$STUB_PUBLIC"; elif [[ "$ip" == 127.0.0.1 ]]; then mode="$STUB_LOOPBACK"; else mode="$STUB_FALLBACK"; fi
echo "${ip:-public} $mode" >> "$STUB_CURL_LOG"
case "$mode" in
  ok)      code=200; type=application/json; body="{\"status\":\"ok\",\"release\":\"$STUB_SHA\",\"database\":\"ok\"}" ;;
  old)     code=200; type=application/json; body='{"status":"ok","release":"ffffffffffffffffffffffffffffffffffffffff","database":"ok"}' ;;
  dbfail)  code=503; type=application/json; body="{\"status\":\"fail\",\"release\":\"$STUB_SHA\",\"database\":\"fail\"}" ;;
  blocked) code=403; type=text/html; body='<html><title>Access denied</title>Imunify360 bot protection</html>' ;;
  challenge) code=200; type='text/html; charset=UTF-8'; body="<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>One moment</title><meta name=\"viewport\" content=\"width=device-width\"><style>body{font-family:sans-serif}</style></head><body><noscript>Enable JavaScript</noscript><script nonce=\"abc123\">document.cookie='x=1';location.reload()</script></body></html>" ;;
  refused) code=000; type=""; body="" ;;
esac
[[ -n "$out" ]] && printf '%s' "$body" > "$out"
fmt="${fmt//%\{http_code\}/$code}"
printf '%s' "${fmt//%\{content_type\}/$type}"
[[ "$mode" == refused ]] && exit 7
exit 0
CURL
chmod +x "$WORK/bin/curl"

# Stub ssh: runs the remote command locally, with the script on stdin.
cat > "$WORK/bin/ssh" <<'SSH'
#!/usr/bin/env bash
exec bash -c "$2"
SSH
chmod +x "$WORK/bin/ssh"

check() { if eval "$2"; then echo "PASS  $1"; else echo "FAIL  $1"; FAILED=1; fi; }
FAILED=0
health() { bash "$here/remote.sh" health "$STUB_SHA" pos.example.test 65.181.111.250 2 0; }
gate() {
  GITHUB_STEP_SUMMARY="$WORK/summary.md" SERVER_ATTEMPTS=2 SERVER_DELAY=0 PUBLIC_ATTEMPTS=2 PUBLIC_DELAY=0 \
    bash "$here/health-gate.sh" "$STUB_SHA" https://pos.example.test/up 65.181.111.250
}
reset() { : > "$STUB_CURL_LOG"; : > "$WORK/summary.md"; }

echo "== remote.sh health (the gate)"
reset; export STUB_LOOPBACK=ok STUB_FALLBACK=ok
check "healthy over the loopback" 'out=$(health 2>&1) && grep -q "healthy via 127.0.0.1" <<< "$out"'
check "the fallback IP is not asked when the loopback answers" '! grep -q "^65.181.111.250" "$STUB_CURL_LOG"'

reset; export STUB_LOOPBACK=refused STUB_FALLBACK=ok
check "falls back to the server IP when the loopback gives no answer" 'out=$(health 2>&1) && grep -q "healthy via 65.181.111.250" <<< "$out"'

reset; export STUB_LOOPBACK=old STUB_FALLBACK=ok
check "an old release fails" '! health >/dev/null 2>&1'
check "an HTTP answer from the loopback is final (no fallback)" '! grep -q "^65.181.111.250" "$STUB_CURL_LOG"'
check "the failure logs the HTTP code and a body snippet" 'out=$(health 2>&1); grep -q "HTTP 200: {\"status\":\"ok\",\"release\":\"ffff" <<< "$out"'

reset; export STUB_LOOPBACK=dbfail
check "a database failure fails" 'out=$(health 2>&1); [[ $? -ne 0 ]] && grep -q "HTTP 503" <<< "$out"'

check "rejects a malformed SHA or host" '! bash "$here/remote.sh" health nope pos.example.test 2>/dev/null && ! bash "$here/remote.sh" health "$STUB_SHA" "bad host;rm" 2>/dev/null'

echo "== health-gate.sh (gate + non-blocking public check)"
reset; export STUB_LOOPBACK=ok STUB_FALLBACK=ok STUB_PUBLIC=blocked
check "public check blocked, server check ok: succeeds" 'gate >/dev/null 2>&1'
check "...with a warning naming the HTTP code, content type and body" 'gate 2>&1 | grep -q "::warning::.*HTTP 403, content-type text/html.*Imunify360"'
check "...and the same in the job summary" 'gate >/dev/null 2>&1; grep -q "Public health check failed (not blocking)" "$WORK/summary.md" && grep -q "HTTP 403" "$WORK/summary.md"'

check "...a page without a script is not called a bot challenge" '! gate 2>&1 | grep -q "bot protection answered"'

reset; export STUB_LOOPBACK=ok STUB_FALLBACK=ok STUB_PUBLIC=challenge
check "a bot challenge (HTTP 200, HTML with a script past the logged snippet): succeeds" 'gate >/dev/null 2>&1'
check "...and the warning says the host's bot protection answered, not the app" 'gate 2>&1 | grep -q "::warning::.*bot protection answered the runner.s public check instead of the app"'
check "...as does the job summary" 'gate >/dev/null 2>&1; grep -q "the host.s bot protection answered instead of the app (not blocking)" "$WORK/summary.md" && ! grep -q "Public health check failed" "$WORK/summary.md"'

reset; export STUB_LOOPBACK=old STUB_FALLBACK=old STUB_PUBLIC=ok
check "server check fails: the gate fails (the workflow rolls back)" '! gate >/dev/null 2>&1'

reset; export STUB_LOOPBACK=ok STUB_PUBLIC=ok
check "both ok: succeeds without a warning" 'out=$(gate 2>&1) && ! grep -q "::warning::" <<< "$out" && grep -q "Public check from the runner: ok" "$WORK/summary.md"'

exit "$FAILED"
