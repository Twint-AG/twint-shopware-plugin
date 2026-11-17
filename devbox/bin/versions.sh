#!/usr/bin/env bash
# Print what actually runs per instance: PHP, Shopware, TWINT SDK and plugin
# (as installed by Composer), role and — for flex — the current stack.
# Usage: versions.sh [inst …]   (default: core + flex)
set -euo pipefail
# shellcheck disable=SC1091
. "$(dirname "${BASH_SOURCE[0]}")/_lib.sh"
load_env

targets=("$@"); [ ${#targets[@]} -gt 0 ] || targets=("${ALL_INSTANCES[@]}")
printf '%-6s %-5s %-8s %-10s %-7s %-34s %s\n' INST ROLE PHP SHOPWARE SDK PLUGIN "STACK (flex)"
for inst in "${targets[@]}"; do
  role=core; is_flex "$inst" && role=flex
  if ! is_running "$inst"; then printf '%-6s %-5s (stopped)\n' "$inst" "$role"; continue; fi
  php=$(dc --profile extended exec -T "$inst" php -r 'echo PHP_VERSION;' 2>/dev/null || echo "?")
  sw=$(dc --profile extended exec -T "$inst" bash -lc "cd $SW_ROOT && php bin/console --version" 2>/dev/null \
        | grep -oE '[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+' | head -1 || true)
  sdk=$(sw_pkg_version "$inst" twint-ag/sdk)
  plg=$(sw_pkg_version "$inst" twint-ag/twint-shopware-plugin)
  st=""; is_flex "$inst" && st=$(paste -sd, "$DEVBOX_DIR/state/$inst.stack" 2>/dev/null || echo "(no state)")
  printf '%-6s %-5s %-8s %-10s %-7s %-34s %s\n' "$inst" "$role" "$php" "${sw:-?}" "$sdk" "$plg" "$st"
done
