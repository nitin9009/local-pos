#!/usr/bin/env bash
# The post-activation health check (ADR 0013), used by the deploy and
# rollback workflows.
#
#  1. Gate: `remote.sh health` over the existing SSH connection checks /up
#     from the server itself. It fails → this exits 1, and the workflow
#     rolls back.
#  2. Public check from the runner: warning only. The host's firewall
#     (Imunify360) can greylist cloud runner IPs before LiteSpeed, at
#     random. On failure, the HTTP code, content type and body snippet go
#     into the job summary.
#
# Usage: deploy/health-gate.sh <sha> <public-url> [fallback-ip]
# Env:   DEPLOY_SSH         ssh binary (tests use a stub); default ssh
#        DEPLOY_SSH_TARGET  host alias from ~/.ssh/config; default deploy-target
#        PUBLIC_ATTEMPTS / PUBLIC_DELAY  the public check's retries; 6 x 5 s
#        SERVER_ATTEMPTS / SERVER_DELAY  the server check's retries; 24 x 5 s
set -Eeuo pipefail

sha="${1:?usage: health-gate.sh <sha> <public-url> [fallback-ip]}"
url="${2:?usage: health-gate.sh <sha> <public-url> [fallback-ip]}"
fallback="${3:-}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
host="$(sed -E 's#^https?://([^/:]+).*#\1#' <<<"$url")"
summary="${GITHUB_STEP_SUMMARY:-/dev/null}"

echo "== gating check, from the server"
# The arguments are meant to expand here, on the runner.
# shellcheck disable=SC2029
if ! "${DEPLOY_SSH:-ssh}" "${DEPLOY_SSH_TARGET:-deploy-target}" \
    "bash -s -- health $sha $host ${fallback:--} ${SERVER_ATTEMPTS:-24} ${SERVER_DELAY:-5}" < "$here/remote.sh"; then
    echo "::error::Release $sha is not healthy when checked from the server."
    exit 1
fi

echo "== public check, from this runner (not blocking)"
if public="$(bash "$here/healthcheck.sh" "$url" "$sha" "${PUBLIC_ATTEMPTS:-6}" "${PUBLIC_DELAY:-5}" 2>&1)"; then
    echo "$public"
    echo "- Public check from the runner: ok" >> "$summary"
    exit 0
fi

echo "$public"
last="$(tail -n 1 <<<"$public")"
echo "::warning::The release is healthy on the server, but the public check from this runner failed: $last"
{
    echo "#### Public health check failed (not blocking)"
    echo ""
    echo "The server-side check passed. The runner's request was probably blocked before LiteSpeed (ADR 0013)."
    echo ""
    echo '```'
    tail -n 3 <<<"$public"
    echo '```'
} >> "$summary"
exit 0
