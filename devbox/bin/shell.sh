#!/usr/bin/env bash
# Open a bash shell inside an instance. Usage: shell.sh <sw65|sw66|sw67|sw67x>
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/_lib.sh"
load_env

target="${1:-}"
if ! is_instance "$target"; then
  echo "Usage: shell.sh <${ALL_INSTANCES[*]}>" >&2
  exit 1
fi
dc --profile extended exec "$target" bash
