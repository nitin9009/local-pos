#!/usr/bin/env bash
# Opens an SSH tunnel from this machine to the hosted PostgreSQL.
#
# PostgreSQL on the server listens only on 127.0.0.200:5432. This forwards
# 127.0.0.1:${LOCALPOS_LOCAL_PORT:-5433} to it over SSH. The local end binds to
# 127.0.0.1 only. Keep the terminal open; press Ctrl+C to close the tunnel.
#
# Usage:
#   scripts/tunnel.sh <ssh-port>
#   LOCALPOS_SSH_PORT=<ssh-port> scripts/tunnel.sh
#
# Optional environment variables:
#   LOCALPOS_SSH_KEY    path to your private key
#   LOCALPOS_SSH_USER   defaults to adaptiv1
#   LOCALPOS_SSH_HOST   defaults to s1376.use1.mysecurecloudhost.com
#   LOCALPOS_LOCAL_PORT defaults to 5433
set -euo pipefail

ssh_port="${1:-${LOCALPOS_SSH_PORT:-}}"
local_port="${LOCALPOS_LOCAL_PORT:-5433}"
ssh_user="${LOCALPOS_SSH_USER:-adaptiv1}"
ssh_host="${LOCALPOS_SSH_HOST:-s1376.use1.mysecurecloudhost.com}"

if [[ -z "$ssh_port" ]]; then
    echo "SSH port missing. Usage: scripts/tunnel.sh <ssh-port>, or set LOCALPOS_SSH_PORT." >&2
    exit 1
fi

args=(
    -N
    -L "127.0.0.1:${local_port}:127.0.0.200:5432"
    -p "$ssh_port"
    -o ExitOnForwardFailure=yes
    -o ServerAliveInterval=30
    -o ServerAliveCountMax=3
)
if [[ -n "${LOCALPOS_SSH_KEY:-}" ]]; then
    args+=(-i "$LOCALPOS_SSH_KEY")
fi

echo "Tunnel: 127.0.0.1:${local_port} -> ${ssh_host} (127.0.0.200:5432). Press Ctrl+C to close."
exec ssh "${args[@]}" "${ssh_user}@${ssh_host}"
