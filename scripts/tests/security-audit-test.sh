#!/usr/bin/env bash
# Exercises scripts/security-audit.sh with stub composer, npm and gh.
#
# Usage: scripts/tests/security-audit-test.sh
# The checks are single-quoted on purpose: check() evaluates them later, so
# the helper functions look unreachable to ShellCheck (SC2317).
# shellcheck disable=SC2016,SC2317
set -uo pipefail

script="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/security-audit.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
mkdir -p "$WORK/bin" "$WORK/repo/server"
export PATH="$WORK/bin:$PATH" GH_LOG="$WORK/gh.log" GITHUB_SHA=abc123

# composer / npm: exit with STUB_COMPOSER / STUB_NPM (0 clean, 1 advisories).
for tool in composer npm; do
  cat > "$WORK/bin/$tool" <<STUB
#!/usr/bin/env bash
var=STUB_$(tr '[:lower:]' '[:upper:]' <<< "$tool")
echo "$tool audit output: \${!var} \${STUB_DETAIL:-}"
exit "\${!var}"
STUB
  chmod +x "$WORK/bin/$tool"
done

# gh: logs each call; `issue list` prints STUB_OPEN_ISSUE; `issue view` prints STUB_ISSUE_BODY.
cat > "$WORK/bin/gh" <<'GH'
#!/usr/bin/env bash
echo "$*" >> "$GH_LOG"
case "$1 $2" in
  "issue list") echo "${STUB_OPEN_ISSUE:-}" ;;
  "issue view") echo "${STUB_ISSUE_BODY:-}" ;;
esac
exit 0
GH
chmod +x "$WORK/bin/gh"

check() { if eval "$2"; then echo "PASS  $1"; else echo "FAIL  $1"; FAILED=1; fi; }
FAILED=0
run() { : > "$GH_LOG"; bash "$script" "$WORK/repo" > "$WORK/out.txt" 2>&1; }

echo "== clean"
export STUB_COMPOSER=0 STUB_NPM=0 STUB_OPEN_ISSUE=""
check "clean, no issue: succeeds and touches no issue" 'run && ! grep -q "issue create\|issue close" "$GH_LOG"'
export STUB_OPEN_ISSUE=7
check "clean with an open issue: closes it" 'run && grep -q "^issue close 7" "$GH_LOG"'

echo "== advisories"
export STUB_COMPOSER=0 STUB_NPM=1 STUB_OPEN_ISSUE=""
check "advisory, no issue: fails and opens one labelled issue" '! run && grep -q "^issue create --title Security advisory blocks deploys --label security-advisory" "$GH_LOG"'
check "...after making sure the label exists" 'run; grep -q "^label create security-advisory" "$GH_LOG"'

export STUB_OPEN_ISSUE=7 STUB_ISSUE_BODY="<!-- findings: 0000000000000000 -->"
check "advisory, issue open with other findings: updates it, no new issue" '! run && grep -q "^issue edit 7" "$GH_LOG" && grep -q "^issue comment 7" "$GH_LOG" && ! grep -q "issue create" "$GH_LOG"'

fingerprint="$(printf '%s\n%s\n' "composer audit output: 0 " "npm audit output: 1 " | sha256sum | cut -c1-16)"
export STUB_ISSUE_BODY="<!-- findings: $fingerprint -->"
check "advisory, issue already describes it: no edit, no comment" '! run && ! grep -q "issue edit\|issue comment\|issue create" "$GH_LOG"'

exit "$FAILED"
