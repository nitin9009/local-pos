#!/usr/bin/env bash
# Runs a command with no network access (ADR 0019 amendment). The command runs
# in a new network namespace that holds only loopback, so anything that tries
# to reach the internet during the build (a font host, a CDN) fails the build
# instead of quietly depending on it.
#
# Linux CI runners only: needs passwordless sudo, unshare, setpriv and ip.
# The command runs as the calling user, with HOME and PATH kept.
#
#   bash scripts/offline.sh npm run build
set -euo pipefail

if [ "$#" -eq 0 ]; then
  echo "usage: $0 command [args...]" >&2
  exit 2
fi

# shellcheck disable=SC2016 # expanded inside the namespace, not here
exec sudo unshare --net -- bash -c '
  set -euo pipefail
  ip link set lo up
  uid="$1"; gid="$2"; home="$3"; path="$4"; shift 4

  as_caller() {
    setpriv --reuid="$uid" --regid="$gid" --init-groups env HOME="$home" PATH="$path" "$@"
  }

  # Prove the network is really gone before trusting a green build.
  if as_caller node -e "fetch(\"https://registry.npmjs.org/\").then(() => process.exit(0), () => process.exit(1))"; then
    echo "offline.sh: the network is still reachable; refusing to run." >&2
    exit 1
  fi

  as_caller "$@"
' offline.sh "$(id -u)" "$(id -g)" "$HOME" "$PATH" "$@"
