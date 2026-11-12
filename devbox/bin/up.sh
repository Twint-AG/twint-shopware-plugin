#!/usr/bin/env bash
# Start the stack (or instances). Usage: up.sh [all|sw65|sw66|sw67|sw67x|a,b]
#   all = proxy + core (sw65 sw66 sw67) + dashboard + mailpit. The flex instance
#   sw67x (profile "extended") starts only when named, with its current stack.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/_lib.sh"
load_env

# Generate the Traefik basic-auth htpasswd from .env creds (protects every
# instance). Must exist before the proxy starts (it mounts ./auth read-only).
AUTH_DIR="$DEVBOX_DIR/auth"
mkdir -p "$AUTH_DIR"
: "${BASIC_AUTH_USER:?set BASIC_AUTH_USER in .env}"
: "${BASIC_AUTH_PASSWORD:?set BASIC_AUTH_PASSWORD in .env}"
printf '%s:%s\n' "$BASIC_AUTH_USER" \
  "$(openssl passwd -apr1 -stdin <<<"$BASIC_AUTH_PASSWORD")" > "$AUTH_DIR/htpasswd"
chmod 600 "$AUTH_DIR/htpasswd"
echo "==> basic auth ready (user: $BASIC_AUTH_USER)"

target="${1:-all}"
if [ "$target" = "all" ]; then
  dc up -d
else
  resolve_targets "$target"
  for inst in "${RESOLVED_TARGETS[@]}"; do
    if is_flex "$inst"; then
      [ -f "$DEVBOX_DIR/state/$inst.stack" ] \
        || die "$inst has never been created — use: bin/deploy.sh --only $inst [--stack …] <branch>"
      is_running "$inst" || ram_precheck
      start_services "$inst"
    else
      dc up -d proxy "$inst"
    fi
  done
fi

dc ps
