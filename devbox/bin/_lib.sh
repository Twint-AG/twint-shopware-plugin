#!/usr/bin/env bash
# Shared helpers for devbox scripts.
# Source it:  . "$(dirname "${BASH_SOURCE[0]}")/_lib.sh"
#
# Model (control-room spec: docs/superpowers/specs/2026-10-26-devbox-php-matrix-design.md):
#   CORE  sw65 sw66 sw67 — always on, stack pinned, default deploy target.
#   FLEX  sw67x          — compose profile "extended", off by default; recreated
#                          from scratch with any allowed stack via --stack/--php.

set -euo pipefail

DEVBOX_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$DEVBOX_DIR/.env"

INSTANCES=(sw65 sw66 sw67)              # core
EXTENDED_INSTANCES=(sw67x)              # flex
ALL_INSTANCES=("${INSTANCES[@]}" "${EXTENDED_INSTANCES[@]}")
STACK_KEYS="sw php"                     # sw = image (dockware/shopware:<version>), php = PHP minor

# Load and export every var from devbox/.env.
load_env() {
  if [ ! -f "$ENV_FILE" ]; then
    echo "ERROR: $ENV_FILE not found. Copy .env.example to .env and fill it in." >&2
    exit 1
  fi
  set -a
  # shellcheck disable=SC1090
  . "$ENV_FILE"
  set +a
}

# docker compose pinned to the devbox project.
dc() {
  docker compose --project-directory "$DEVBOX_DIR" -f "$DEVBOX_DIR/compose.yaml" "$@"
}

# ════════════════════════════════════════════════════════════════════
# Shared helpers (identical in the Woo / Shopware / Magento devboxes)
# ════════════════════════════════════════════════════════════════════

die() { echo "ERROR: $*" >&2; exit 1; }

# confirm "question" → 0 yes / 1 no. Aborts when there is no TTY and no --yes.
confirm() {
  if [ -n "${DEPLOY_YES:-}" ]; then echo "$1 [y/N] y (--yes)"; return 0; fi
  [ -t 0 ] || die "confirmation required but no TTY — rerun with --yes"
  local a; read -r -p "$1 [y/N] " a; [[ "$a" =~ ^[Yy]$ ]]
}

# Abort before starting/recreating flex containers when RAM is short (no swap here).
ram_precheck() {
  local need="${DEVBOX_MIN_FREE_MB:-4096}" avail
  avail=$(awk '/MemAvailable/{print int($2/1024)}' /proc/meminfo)
  [ "$avail" -ge "$need" ] \
    || die "only ${avail} MB RAM available (< ${need}). Stop other flex instances: docker compose --profile extended stop"
}

# One lock per flex instance, held until the script exits (FD 9 is reserved for this).
flex_lock() {
  mkdir -p "$DEVBOX_DIR/state"
  exec 9>"$DEVBOX_DIR/state/$1.lock"
  flock -n 9 || die "$1 is busy (another deploy/recreate is running)"
}

# parse_args "$@" — deploy.sh flags; sets + exports DEPLOY_* and BRANCH.
# Runs twice (before and after the self-update re-exec); the second pass has no
# args and keeps the exported values.
parse_args() {
  POSITIONAL=()
  while [ $# -gt 0 ]; do
    case "$1" in
      --all)              DEPLOY_ALL=1 ;;
      --only)             [ -n "${2:-}" ] || die "--only requires instance name(s)"; DEPLOY_TARGET="$2"; shift ;;
      --parallel|-p)      PARALLEL=1 ;;
      --stack)            [ -n "${2:-}" ] || die "--stack requires key=value[,key=value…]"; DEPLOY_STACK="${DEPLOY_STACK:+$DEPLOY_STACK,}$2"; shift ;;
      --php)              [ -n "${2:-}" ] || die "--php requires a version, e.g. 8.5"; DEPLOY_STACK="${DEPLOY_STACK:+$DEPLOY_STACK,}php=$2"; shift ;;
      --yes|-y)           DEPLOY_YES=1 ;;
      --fresh-plugin-db)  FRESH_PLUGIN_DB=1 ;;   # phase 2 — accepted, not implemented yet
      --*)                die "unknown flag: $1" ;;
      *)                  POSITIONAL+=("$1") ;;
    esac
    shift
  done
  if [ ${#POSITIONAL[@]} -gt 0 ]; then BRANCH="${POSITIONAL[0]}"; else BRANCH="${BRANCH:-}"; fi
  if [ -z "${DEPLOY_TARGET:-}" ] && [ ${#POSITIONAL[@]} -gt 1 ]; then DEPLOY_TARGET="${POSITIONAL[1]}"; fi
  if [ -n "${DEPLOY_ALL:-}" ] && [ -n "${DEPLOY_TARGET:-}" ]; then die "--all and --only are mutually exclusive"; fi
  if [ -n "${DEPLOY_STACK:-}" ] && { [ -z "${DEPLOY_TARGET:-}" ] || [ "$DEPLOY_TARGET" = all ]; }; then
    die "--stack/--php require --only <flex instance> (${EXTENDED_INSTANCES[*]})"
  fi
  if [ -n "${FRESH_PLUGIN_DB:-}" ] && { [ -z "${DEPLOY_TARGET:-}" ] || [ "$DEPLOY_TARGET" = all ]; }; then
    die "--fresh-plugin-db requires --only <inst>[,<inst>…]"
  fi
  DEPLOY_ALL="${DEPLOY_ALL:-}"; DEPLOY_TARGET="${DEPLOY_TARGET:-}"; PARALLEL="${PARALLEL:-}"
  DEPLOY_STACK="${DEPLOY_STACK:-}"; DEPLOY_YES="${DEPLOY_YES:-}"; FRESH_PLUGIN_DB="${FRESH_PLUGIN_DB:-}"
  export DEPLOY_ALL DEPLOY_TARGET PARALLEL DEPLOY_STACK DEPLOY_YES FRESH_PLUGIN_DB BRANCH
}

is_instance() { local x="${1:-}" i; for i in "${ALL_INSTANCES[@]}"; do [ "$i" = "$x" ] && return 0; done; return 1; }
is_flex()     { local x="${1:-}" i; for i in "${EXTENDED_INSTANCES[@]}"; do [ "$i" = "$x" ] && return 0; done; return 1; }

# resolve_targets [target] → RESOLVED_TARGETS in the CALLER's shell.
#   keyword "all" = core only · --all (DEPLOY_ALL) = core + flex · "a,b" = list.
# Call it directly (not in $(...)) — a subshell would swallow the exit.
resolve_targets() {
  RESOLVED_TARGETS=()
  local t="${1:-}" n names
  if [ -z "$t" ] && [ -n "${DEPLOY_ALL:-}" ]; then RESOLVED_TARGETS=("${ALL_INSTANCES[@]}"); return 0; fi
  t="${t:-${DEPLOY_TARGET:-all}}"
  if [ "$t" = all ]; then RESOLVED_TARGETS=("${INSTANCES[@]}"); return 0; fi
  IFS=',' read -ra names <<<"$t"
  for n in "${names[@]}"; do
    is_instance "$n" || die "unknown instance '$n' (expected: ${ALL_INSTANCES[*]} all)"
    RESOLVED_TARGETS+=("$n")
  done
  if [ -n "${DEPLOY_STACK:-}" ]; then
    for n in "${RESOLVED_TARGETS[@]}"; do
      is_flex "$n" || die "$n is a core instance: its stack is fixed (flex: ${EXTENDED_INSTANCES[*]})"
    done
  fi
}

# ── stack of a flex instance ─────────────────────────────────────────
# State file devbox/state/<inst>.stack: one key=value per line, written only
# after a successful recreate + provision.
declare -A STACK=()
stack_load() {   # stack_load <inst> — state file, else .env default
  STACK=(); local src p kv
  if [ -f "$DEVBOX_DIR/state/$1.stack" ]; then src=$(paste -sd, "$DEVBOX_DIR/state/$1.stack"); else src=$(default_stack "$1"); fi
  IFS=',' read -ra kv <<<"$src"
  for p in "${kv[@]}"; do [ -n "$p" ] && STACK["${p%%=*}"]="${p#*=}"; done
  return 0
}
stack_apply() {  # stack_apply "k=v,…" — overrides on top of the loaded stack
  local p k kv
  IFS=',' read -ra kv <<<"$1"
  for p in "${kv[@]}"; do
    [[ "$p" == *=* ]] || die "bad stack item '$p' (expected key=value)"
    k="${p%%=*}"; [[ " $STACK_KEYS " == *" $k "* ]] || die "unknown stack key '$k' (allowed: $STACK_KEYS)"
    STACK["$k"]="${p#*=}"
  done
}
stack_str()    { local k out=""; for k in $STACK_KEYS; do out+="${out:+,}$k=${STACK[$k]:-}"; done; echo "$out"; }
stack_export() { local k; for k in $STACK_KEYS; do export "STACK_${k^^}=${STACK[$k]:-}"; done; }
stack_write()  { local k; mkdir -p "$DEVBOX_DIR/state"; for k in $STACK_KEYS; do echo "$k=${STACK[$k]:-}"; done > "$DEVBOX_DIR/state/$1.stack"; }
stack_get() {    # stack_get <inst> <key> — explicit STACK_* env > state file > .env default
  local v; v=$(printenv "STACK_${2^^}" || true); [ -n "$v" ] && { echo "$v"; return 0; }
  v=$(sed -n "s/^$2=//p" "$DEVBOX_DIR/state/$1.stack" 2>/dev/null || true); [ -n "$v" ] && { echo "$v"; return 0; }
  default_stack "$1" | tr ',' '\n' | sed -n "s/^$2=//p"
}
nearest_php() {  # nearest_php <wanted> <available…> → highest ≤ wanted, else lowest available
  local w="$1"; shift; local best="" v
  for v in $(printf '%s\n' "$@" | sort -V); do
    [ "$(printf '%s\n' "$v" "$w" | sort -V | tail -1)" = "$w" ] && best="$v"
  done
  echo "${best:-$(printf '%s\n' "$@" | sort -V | head -1)}"
}

# flex_prepare <inst> — called per flex target by deploy.sh, after the self-update.
# Same stack → (re)start only. Different stack / never provisioned → confirm,
# recreate from scratch, provision, write state. Sets FLEX_RECREATED=1 then.
flex_prepare() {
  local inst="$1" cur want
  FLEX_RECREATED=""
  flex_lock "$inst"
  stack_load "$inst"; cur=$(stack_str)
  [ -n "${DEPLOY_STACK:-}" ] && stack_apply "$DEPLOY_STACK"
  check_compat "$inst"                     # may change STACK[php] after a confirmed suggestion
  want=$(stack_str)
  if [ "$cur" = "$want" ] && [ -f "$DEVBOX_DIR/state/$inst.stack" ]; then
    is_running "$inst" || { ram_precheck; start_services "$inst"; }
    if flex_is_provisioned "$inst"; then echo "==> [$inst] stack unchanged: $want"; return 0; fi
    echo "==> [$inst] state says $want but the instance is not provisioned — recreating"
  fi
  confirm "Recreate $inst with $want? All data on $inst will be lost." || die "aborted — nothing changed"
  ram_precheck
  echo "==> [$inst] recreating with $want"
  flex_recreate "$inst" || { stop_services "$inst"; die "recreate of $inst failed — instance left stopped, state unchanged"; }
  stack_export
  "$DEVBOX_DIR/bin/provision.sh" "$inst" || { stop_services "$inst"; die "provision of $inst failed — instance left stopped, state unchanged"; }
  stack_write "$inst"
  # shellcheck disable=SC2034  # read by deploy.sh
  FLEX_RECREATED=1
}

# ════════════════════════════════════════════════════════════════════
# Shopware-specific
# ════════════════════════════════════════════════════════════════════

SW_ROOT=/var/www/html     # same in dockware/dev and dockware/shopware (measured 2026-10-26)

default_stack() { echo "${SW67X_STACK:-sw=dockware/shopware:6.7.16.0,php=8.5}"; }

# Flex images verified to work with these scripts (layout, build scripts, MySQL
# root/root, NODE_VERSION). Add an image here only after a successful
# recreate + deploy + checkout test; SW_FLEX_IMAGES_EXTRA (.env, space-separated)
# is for trying a new image before it is committed here.
SW_FLEX_IMAGES=(dockware/shopware:6.7.9.1 dockware/shopware:6.7.16.0)
sw_flex_image_allowed() {
  local x="$1" i
  # shellcheck disable=SC2086  # word list on purpose
  for i in "${SW_FLEX_IMAGES[@]}" ${SW_FLEX_IMAGES_EXTRA:-}; do [ "$i" = "$x" ] && return 0; done
  return 1
}

is_running() { dc --profile extended ps --status running -q "$1" 2>/dev/null | grep -q .; }

# PHP minors bundled in an image (e.g. "8.2 8.3 8.4"), read from the image
# itself and cached in devbox/state/ — dockware crashes the container when
# PHP_VERSION names a version the image does not ship. Pulls the image if needed.
image_phps() {
  local img="$1" cache out
  mkdir -p "$DEVBOX_DIR/state"
  cache="$DEVBOX_DIR/state/phps-$(printf '%s' "$img" | tr -c 'a-zA-Z0-9.' '_').list"
  if [ ! -s "$cache" ]; then
    echo "==> reading bundled PHP versions of $img (pulls the image on first use)" >&2
    out=$(docker run --rm --entrypoint sh "$img" -c \
      'ls /usr/bin /etc/php 2>/dev/null | sed -n "s/^php\\(8\\.[0-9][0-9]*\\)\$/\\1/p; s/^\\(8\\.[0-9][0-9]*\\)\$/\\1/p"' 2>/dev/null \
      | sort -uV | tr '\n' ' ') || true
    [ -n "${out// /}" ] || die "could not read the bundled PHP versions of $img (docker pull $img ?)"
    printf '%s\n' "$out" > "$cache"
  fi
  cat "$cache"
}

# Compatibility: image must be allowlisted, PHP must be bundled in it (min AND max).
# The PHP range of shopware/core itself is enforced by the image: dockware only
# ships PHP versions the Shopware version of the tag supports.
check_compat() {
  local img="${STACK[sw]}" php="${STACK[php]}" avail sugg
  sw_flex_image_allowed "$img" \
    || die "image '$img' is not in the allowlist (${SW_FLEX_IMAGES[*]} ${SW_FLEX_IMAGES_EXTRA:-}) — see SW_FLEX_IMAGES in _lib.sh"
  avail=$(image_phps "$img")
  [[ " $avail " == *" $php "* ]] && return 0
  # shellcheck disable=SC2086  # $avail is a word list on purpose
  sugg=$(nearest_php "$php" $avail)
  # shellcheck disable=SC2086
  confirm "⚠ $img bundles PHP $(echo $avail | awk '{print $1" – "$NF}') (requested $php). Use PHP $sugg instead?" \
    || die "aborted — nothing changed"
  STACK[php]="$sugg"
}

# compose reads SW67X_IMAGE / SW67X_PHP_VERSION from the shell env (exported
# here from the stack) — do not set them in .env: a shell value wins over .env.
export_flex_env() { export SW67X_IMAGE="${STACK[sw]}" SW67X_PHP_VERSION="${STACK[php]}"; }

start_services() {
  if is_flex "$1"; then stack_load "$1"; export_flex_env; fi
  # --no-deps: never touch the proxy / core instances from a flex run.
  dc --profile extended up -d --no-deps "$1"
}
stop_services() { dc --profile extended stop "$1" >/dev/null 2>&1 || true; }

# Provision marker: written only by provision.sh (dockware ships .env in the image).
is_provisioned() { dc --profile extended exec -T "$1" test -f "$SW_ROOT/config/packages/z-devbox-proxy.yaml" 2>/dev/null; }
flex_is_provisioned() { is_running "$1" && is_provisioned "$1"; }

# wait_sw_ready <inst> — dockware starts MySQL and (dockware/shopware) unpacks
# Shopware asynchronously after the container starts; bin/console fails before that.
wait_sw_ready() {
  local inst="$1"
  is_running "$inst" || die "[$inst] is not running (bin/up.sh $inst)"
  for _ in $(seq 1 90); do
    dc --profile extended exec -T "$inst" bash -lc "cd $SW_ROOT && php bin/console --version" >/dev/null 2>&1 && return 0
    sleep 10
  done
  die "[$inst] Shopware not ready after 15 min (check: docker compose logs $inst)"
}

# Destroy + recreate a flex instance (container, html volume, db volume).
flex_recreate() {
  local inst="$1"
  dc --profile extended rm -sf "$inst" >/dev/null 2>&1 || true
  docker volume rm -f "devbox_${inst}_html" "devbox_${inst}_db" >/dev/null
  export_flex_env
  echo "==> [$inst] starting $SW67X_IMAGE with PHP $SW67X_PHP_VERSION"
  dc --profile extended up -d --no-deps "$inst" && wait_sw_ready "$inst"
}

# TWINT staging test credentials: no scriptable path for Shopware yet (spec ›
# "TWINT test credentials on recreate", spike open) — remind instead of failing.
apply_twint_credentials() {
  echo "NOTE: [$1] enter the TWINT test credentials in the admin (Settings › Extensions › TWINT) — not automated for Shopware yet."
}

# Installed version of a composer package inside an instance ("-" when absent).
sw_pkg_version() {   # sw_pkg_version <inst> <vendor/package>
  # shellcheck disable=SC2016  # PHP code
  dc --profile extended exec -T -e PKG="$2" "$1" php -r '
    $j = json_decode((string) @file_get_contents("'"$SW_ROOT"'/vendor/composer/installed.json"), true);
    foreach (($j["packages"] ?? $j ?? []) as $p) {
        if (($p["name"] ?? "") === getenv("PKG")) { echo ltrim((string) ($p["version"] ?? "?"), "v"); exit; }
    }
    echo "-";' 2>/dev/null || echo "?"
}
