#!/usr/bin/env bash
# Stop the stack (or one instance). Volumes (data) are preserved; never uses -v.
# Usage: down.sh [all|sw65|sw66|sw67|sw67x|a,b]   (all = everything incl. a running flex instance)
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/_lib.sh"
load_env

target="${1:-all}"
if [ "$target" = "all" ]; then
  dc --profile extended down
else
  resolve_targets "$target"
  dc --profile extended stop "${RESOLVED_TARGETS[@]}"
  dc --profile extended rm -f "${RESOLVED_TARGETS[@]}"
fi
