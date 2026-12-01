#!/usr/bin/env bash
# Daily security audit of main's lock files (ADR 0013, amendment of 1 Dec 2026).
#
# Runs the same audits as CI: `composer audit` and `npm audit`. A newly
# published advisory fails CI on main and so blocks every deploy; this finds
# it first, and says so in one GitHub issue:
#   - advisories found, no open issue  -> open one (label security-advisory)
#   - advisories found, issue open     -> update it only if the findings changed
#   - clean                            -> close the open issue, if any
# Exits 1 while advisories remain, so the workflow run shows red too.
#
# Usage: scripts/security-audit.sh [repository-root]
# Needs: composer, npm, and gh authenticated with issues: write (GH_TOKEN).
set -Eeuo pipefail

root="$(cd "${1:-.}" && pwd)"
label="security-advisory"
title="Security advisory blocks deploys"
sha="${GITHUB_SHA:-$(git -C "$root" rev-parse HEAD 2>/dev/null || echo unknown)}"
run_url="${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY:-}/actions/runs/${GITHUB_RUN_ID:-}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

composer_status=0
npm_status=0
(cd "$root/server" && composer audit --locked --no-interaction) > "$work/composer.txt" 2>&1 || composer_status=$?
(cd "$root" && npm audit) > "$work/npm.txt" 2>&1 || npm_status=$?

existing="$(gh issue list --label "$label" --state open --json number --jq '.[0].number // empty')"

if (( composer_status == 0 && npm_status == 0 )); then
    echo "Audits clean at $sha."
    if [[ -n "$existing" ]]; then
        gh issue close "$existing" --comment "Audits are clean again at \`$sha\` ($run_url). Deploys are unblocked."
        echo "Closed issue #$existing."
    fi
    exit 0
fi

# Same findings -> same fingerprint -> no new noise on the issue.
fingerprint="$(cat "$work/composer.txt" "$work/npm.txt" | sha256sum | cut -c1-16)"

section() { # title, status, file
    local result="advisories found (exit $2)"
    if (( $2 == 0 )); then
        result="clean"
    fi
    echo "### $1: $result"
    echo ""
    echo '```'
    head -c 30000 "$3"
    echo '```'
    echo ""
}

{
    echo "<!-- findings: $fingerprint -->"
    echo "A security audit of \`main\` found advisories. CI fails on \`main\` while they remain, so **deploys are blocked**."
    echo ""
    echo "**Fix PR first** (ADR 0013, amendment of 1 Dec 2026): before anything else merges, open a small PR that updates the affected package (lock file only where possible; no \`--force\`), and get all four CI jobs green."
    echo ""
    echo "Checked at \`$sha\`: $run_url"
    echo ""
    section "composer audit" "$composer_status" "$work/composer.txt"
    section "npm audit" "$npm_status" "$work/npm.txt"
    echo "This issue closes itself when the daily audit is clean."
} > "$work/body.md"

gh label create "$label" --color B60205 --description "An advisory blocks deploys until the fix PR merges" --force > /dev/null

if [[ -z "$existing" ]]; then
    gh issue create --title "$title" --label "$label" --body-file "$work/body.md"
    echo "Opened an issue."
elif ! gh issue view "$existing" --json body --jq .body | grep -q "findings: $fingerprint"; then
    gh issue edit "$existing" --body-file "$work/body.md" > /dev/null
    gh issue comment "$existing" --body "The findings changed at \`$sha\` ($run_url); the description is updated."
    echo "Updated issue #$existing."
else
    echo "Issue #$existing already describes these findings."
fi

exit 1
