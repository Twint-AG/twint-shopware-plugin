#!/usr/bin/env bash
# Deploy the TWINT plugin to ALL instances via Composer, always at the ref the
# host clone is checked out on — so the checkout and the installed ref can never
# diverge.
#
# Usage:
#   devbox/bin/deploy.sh [branch]                      # core instances (sw65 sw66 sw67) — unchanged default
#   devbox/bin/deploy.sh --parallel [branch]           # same, all at once
#   devbox/bin/deploy.sh --only sw67,sw67x [branch]    # selected instances (flex auto-started)
#   devbox/bin/deploy.sh --all [branch]                # core + flex (flex keeps its current stack)
#   devbox/bin/deploy.sh --only sw67x --stack sw=dockware/shopware:6.7.16.0,php=8.5 [branch]
#   devbox/bin/deploy.sh --only sw67x --php 8.4 [branch]   # change PHP only (image from the current stack)
#   add --yes to answer prompts (required without a TTY)
#
# Flex (sw67x): a different stack = destroy + recreate from scratch (data on
# sw67x is lost), after a compatibility check (image allowlisted, PHP bundled in
# it) and a confirmation. Core instances never change their stack.
#
# NOTE: the ref you deploy must itself contain devbox/ (this tooling lives in the
# plugin repo). Deploying a ref without devbox/ would remove this script on
# checkout. Deploy your feature branch, or master once devbox/ is merged.
set -euo pipefail
SELF_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# shellcheck disable=SC1091
. "$SELF_DIR/_lib.sh"
# Flags may appear in any position; they are exported so they survive the
# re-exec below (second pass runs without args and keeps the exported values).
parse_args "$@"
if [ -n "$DEPLOY_ALL" ] && [ -n "$PARALLEL" ]; then
  echo "ERROR: --all + --parallel is not supported (4 concurrent builds would OOM the no-swap box)." >&2
  echo "       Use --all (sequential) or --parallel without --all." >&2
  exit 1
fi

# First pass: bring the host clone to the ref to deploy, then re-exec once.
#   - with a ref arg: fetch + checkout that ref (reset to origin for a branch)
#   - without:        pull --ff-only the current branch
# Opt out of any git work with DEVBOX_NO_SELF_UPDATE=1.
if [ -z "${DEVBOX_READY:-}" ] && [ -z "${DEVBOX_NO_SELF_UPDATE:-}" ] \
   && git -C "$SELF_DIR" rev-parse --git-dir >/dev/null 2>&1; then
  export GIT_TERMINAL_PROMPT=0
  if [ -n "$BRANCH" ]; then
    echo "==> checking out '$BRANCH' on the host clone"
    git -C "$SELF_DIR" fetch --all --prune
    if git -C "$SELF_DIR" rev-parse --verify --quiet "origin/$BRANCH" >/dev/null; then
      git -C "$SELF_DIR" checkout -B "$BRANCH" "origin/$BRANCH"
      git -C "$SELF_DIR" reset --hard "origin/$BRANCH"
    else
      git -C "$SELF_DIR" checkout "$BRANCH"   # tag or commit (detached)
    fi
  else
    echo "==> updating current branch (git pull --ff-only)"
    git -C "$SELF_DIR" pull --ff-only \
      || echo "WARNING: git pull failed; continuing with current checkout" >&2
  fi
  # A branch created before this tooling was merged carries the old deploy.sh,
  # which silently ignores the new flags and deploys the core instances only.
  if ! grep -q 'parse_args' "$SELF_DIR/_lib.sh" 2>/dev/null \
     && [ -n "$DEPLOY_ALL$DEPLOY_TARGET$DEPLOY_STACK$FRESH_PLUGIN_DB" ]; then
    echo "WARNING: this branch has an old devbox/ — --all/--only/--stack/--php are IGNORED." >&2
    echo "         Merge master into the branch to use them." >&2
  fi
  exec env DEVBOX_READY=1 "$0"           # re-exec the (possibly updated) script
fi

load_env

# The branch the host clone is on IS what gets deployed. Composer installs the
# matching dev-<branch> from GitLab, so checkout and install can never diverge.
BRANCH="$(git -C "$SELF_DIR" rev-parse --abbrev-ref HEAD)"
if [ "$BRANCH" = "HEAD" ]; then
  REPO_ROOT="$(git -C "$SELF_DIR" rev-parse --show-toplevel)"
  echo "ERROR: clone is in detached HEAD (no branch to deploy)." >&2
  echo "       Check out a branch first:  git -C $REPO_ROOT checkout <branch>" >&2
  exit 1
fi
CONSTRAINT="dev-${BRANCH}"

PLUGIN="TwintPayment"
PLUGIN_PACKAGE="twint-ag/twint-shopware-plugin"
GITLAB_USERNAME="${GITLAB_USERNAME:?GITLAB_USERNAME not set in .env}"
SDK_REMOTE="${SDK_REMOTE:?SDK_REMOTE not set in .env (host+path of the private twint-ag/sdk repo)}"

# Normalize a remote to scheme-less host/path. Accepts any of:
#   git@host:group/repo.git (SSH)   host/group/repo.git   https://host/group/repo.git
norm_remote() {
  local r="$1"
  r="${r#https://}"; r="${r#http://}"; r="${r#git@}"; r="${r/://}"
  printf '%s' "$r"
}
GIT_NP="$(norm_remote "$GIT_REMOTE")"
GITLAB_HOST="${GIT_NP%%/*}"            # e.g. git.nfq.asia
VCS_URL="https://${GIT_NP}"
SDK_NP="$(norm_remote "$SDK_REMOTE")"
SDK_HOST="${SDK_NP%%/*}"
SDK_URL="https://${SDK_NP}"

# Validate the targets before the log redirect, so usage errors reach the console.
resolve_targets
[ -n "$FRESH_PLUGIN_DB" ] && die "--fresh-plugin-db is not implemented yet (phase 2)"

# Per-deploy log: tee everything below to a timestamped file + the console, so
# each deploy's full process is recorded. Logs live in devbox/logs/ (gitignored).
LOG_DIR="$DEVBOX_DIR/logs"
mkdir -p "$LOG_DIR"
LOG_FILE="$LOG_DIR/deploy-$(date +%Y%m%d-%H%M%S)-${BRANCH//\//-}.log"
exec > >(tee -a "$LOG_FILE") 2>&1
echo "==> deploy started $(date -Is) | branch=$BRANCH | constraint=$CONSTRAINT | targets=${RESOLVED_TARGETS[*]}${DEPLOY_STACK:+ | stack=$DEPLOY_STACK} | log=$LOG_FILE"

# 0) Flex instances first: answer prompts before the long deploy; recreate if
#    needed (never inside a parallel job).
declare -A RECREATED=()
for inst in "${RESOLVED_TARGETS[@]}"; do
  if is_flex "$inst"; then
    flex_prepare "$inst"
    [ -n "$FLEX_RECREATED" ] && RECREATED[$inst]=1
  fi
done
# Default path: say so when a flex instance runs but is not a target.
for inst in "${EXTENDED_INSTANCES[@]}"; do
  if [[ " ${RESOLVED_TARGETS[*]} " != *" $inst "* ]] && is_running "$inst"; then
    echo "NOTE: flex instance $inst is running but not deployed (use --only $inst or --all)"
  fi
done

# Targets that can be deployed: running + provisioned. Nothing is skipped silently.
failed=()
DEPLOY_TARGETS=()
for inst in "${RESOLVED_TARGETS[@]}"; do
  if ! is_running "$inst"; then
    echo "ERROR: [$inst] is not running (core: bin/up.sh $inst)" >&2; failed+=("$inst"); continue
  fi
  if ! is_provisioned "$inst"; then
    echo "ERROR: [$inst] not provisioned — run bin/provision.sh $inst first; skipping" >&2; failed+=("$inst"); continue
  fi
  # A flex instance that was just (re)started needs MySQL/Shopware up first.
  if is_flex "$inst"; then wait_sw_ready "$inst"; fi
  DEPLOY_TARGETS+=("$inst")
done

deploy_to() {
  local inst="$1"

  # Set this instance's APP_URL to its hostname (dockware bakes http://localhost).
  # Symfony reads APP_URL from the OS env (set in compose), but keep the container
  # .env file consistent so anything reading it directly sees the correct URL.
  echo "==> [$inst] setting APP_URL=https://${inst}-${DOMAIN_BASE}"
  dc --profile extended exec -T "$inst" bash -lc "sed -i 's#^APP_URL=.*#APP_URL=https://${inst}-${DOMAIN_BASE}#' /var/www/html/.env"

  echo "==> [$inst] configuring Composer VCS repos + http-basic auth"
  # Self-hosted GitLab: plain VCS repo + http-basic (username + token) so Composer
  # resolves via git over HTTPS (read_repository), no API scope needed. --auth
  # writes to the project auth.json (in the html volume); the token is passed as
  # an argument, never echoed by this script.
  dc --profile extended exec -T "$inst" composer config repositories.twint vcs "$VCS_URL"
  dc --profile extended exec -T "$inst" composer config --auth "http-basic.${GITLAB_HOST}" "$GITLAB_USERNAME" "$GITLAB_TOKEN"
  dc --profile extended exec -T "$inst" composer config repositories.sdk vcs "$SDK_URL"
  dc --profile extended exec -T "$inst" composer config --auth "http-basic.${SDK_HOST}" "$GITLAB_USERNAME" "$GITLAB_TOKEN"

  echo "==> [$inst] installing ${PLUGIN_PACKAGE}:${CONSTRAINT} (dist, clean extract)"
  # Allow the SDK's HTTP-client discovery plugin (blocked by default in composer 2.2+).
  dc --profile extended exec -T "$inst" composer config --no-plugins allow-plugins.php-http/discovery true
  # Point composer.json at the target ref (no install yet), wipe any prior copy,
  # then install as a DIST archive. --prefer-dist means no .git in vendor, so the
  # Shopware build writing node_modules/compiled assets into the package dir never
  # trips composer's "uncommitted changes" check on the next deploy; and
  # .gitattributes export-ignore trims the archive to the plugin runtime (no
  # devbox/infra/tests copied recursively into vendor).
  dc --profile extended exec -T "$inst" composer require --no-update "${PLUGIN_PACKAGE}:${CONSTRAINT}"
  dc --profile extended exec -T "$inst" rm -rf "/var/www/html/vendor/${PLUGIN_PACKAGE}"
  dc --profile extended exec -T "$inst" composer update "${PLUGIN_PACKAGE}" \
    --prefer-dist --with-all-dependencies --no-interaction --no-progress

  # With a read_repository-only token there is no GitLab API dist, so composer
  # clones the whole repo into vendor, ignoring .gitattributes export-ignore.
  # Trim the installed copy to match export-ignore (+ drop .git) so the vendor
  # plugin does not recursively carry devbox/infra/tests/etc.
  echo "==> [$inst] trimming vendor plugin to export-ignore (no recursive devbox/infra)"
  dc --profile extended exec -T "$inst" bash -lc '
    p=/var/www/html/vendor/twint-ag/twint-shopware-plugin
    cd "$p" || exit 0
    rm -rf .git
    if [ -f .gitattributes ]; then
      while read -r path rest; do
        case "$rest" in *export-ignore*) rm -rf $path ;; esac
      done < .gitattributes
    fi
  '

  # Clear cache first so Shopware sees the freshly-installed plugin code/version
  # (otherwise the version relabel below can lag a deploy behind).
  echo "==> [$inst] clear cache (pick up new plugin version)"
  dc --profile extended exec -T "$inst" php bin/console cache:clear -q || true

  # Reconcile plugin state idempotently: install+activate if new; always update
  # (relabels version to the deployed ref + runs migrations); ensure active.
  # || true absorbs benign "already installed/active" notices — real failures
  # still show in the deploy log.
  echo "==> [$inst] refresh + install + update + activate"
  dc --profile extended exec -T "$inst" php bin/console plugin:refresh
  dc --profile extended exec -T "$inst" php bin/console plugin:install --activate "$PLUGIN" || true
  dc --profile extended exec -T "$inst" php bin/console plugin:update "$PLUGIN" || true
  dc --profile extended exec -T "$inst" php bin/console plugin:activate "$PLUGIN" || true

  # dockware 6.5.x build-administration.sh installs admin deps with --production,
  # which omits the devDependencies the webpack build needs (patch-package,
  # ts-morph, webpack plugins) -> build fails. Drop --production so it installs
  # full deps. Harmless no-op on images whose scripts don't use --production.
  dc --profile extended exec -T "$inst" bash -lc "sed -i 's/npm install --prefer-offline --production/npm install --prefer-offline/g' bin/build-administration.sh bin/build-storefront.sh"
  echo "==> [$inst] build administration + storefront"
  dc --profile extended exec -T "$inst" bash -lc 'bin/build-administration.sh && bin/build-storefront.sh'

  echo "==> [$inst] cache:clear"
  dc --profile extended exec -T "$inst" php bin/console cache:clear
}

echo "==> deploying ${PLUGIN_PACKAGE}:${CONSTRAINT} to: ${DEPLOY_TARGETS[*]:-(nothing deployable)}${PARALLEL:+ (parallel, all at once)}"
if [ -z "$PARALLEL" ]; then
  # Sequential (default): one instance at a time; full output stays in the main
  # log. A failure on one instance must not skip the others — the point of this
  # tool is validating every PHP / Shopware lane in one run. The subshell keeps
  # errexit active inside deploy_to (it would be ignored in an `if` condition).
  for inst in "${DEPLOY_TARGETS[@]}"; do
    set +e; ( set -e; deploy_to "$inst" ); rc=$?; set -e
    if [ "$rc" -eq 0 ]; then echo "==> [$inst] done"; else echo "ERROR: [$inst] deploy failed (rc=$rc)" >&2; failed+=("$inst"); fi
  done
else
  # Parallel: launch every instance at once. Each job writes to its OWN log so
  # their output doesn't interleave into an unreadable mess; then wait on each
  # and collect exit codes. Indexed arrays (not associative) for portability.
  ts="$(date +%Y%m%d-%H%M%S)"
  pids=(); insts=(); ilogs=()
  for inst in "${DEPLOY_TARGETS[@]}"; do
    ilog="$LOG_DIR/deploy-${ts}-${BRANCH//\//-}-${inst}.log"
    ( deploy_to "$inst" ) >"$ilog" 2>&1 &
    pids+=("$!"); insts+=("$inst"); ilogs+=("$ilog")
    echo "==> [$inst] started (pid $!) -> $ilog"
  done
  pfailed=()
  for i in "${!pids[@]}"; do
    if wait "${pids[$i]}"; then
      echo "==> [${insts[$i]}] OK"
    else
      echo "==> [${insts[$i]}] FAILED (see ${ilogs[$i]})"
      pfailed+=("${insts[$i]}")
    fi
  done
  # One sequential retry for any failures — e.g. a transient OOM during the 3x
  # build burst; retried alone, the box has full RAM/CPU headroom again.
  stillfailed=()
  if [ "${#pfailed[@]}" -gt 0 ]; then
    echo "==> retrying failed instance(s) sequentially: ${pfailed[*]}"
    for inst in "${pfailed[@]}"; do
      ilog="$LOG_DIR/deploy-${ts}-${BRANCH//\//-}-${inst}-retry.log"
      set +e; ( set -e; deploy_to "$inst" ) >"$ilog" 2>&1; rc=$?; set -e
      if [ "$rc" -eq 0 ]; then
        echo "==> [$inst] OK on retry"
      else
        echo "==> [$inst] STILL FAILED (see $ilog)"
        stillfailed+=("$inst")
      fi
    done
  fi
  [ "${#stillfailed[@]}" -gt 0 ] && failed+=("${stillfailed[@]}")
fi

if [ "${#failed[@]}" -gt 0 ]; then
  echo "==> deploy finished WITH FAILURES on: ${failed[*]}  (branch=$BRANCH, log=$LOG_FILE)" >&2
  exit 1
fi
echo "==> all targets on ${CONSTRAINT}: ${RESOLVED_TARGETS[*]}${RECREATED[*]:+ (recreated: ${!RECREATED[*]})}"
"$DEVBOX_DIR/bin/versions.sh" "${RESOLVED_TARGETS[@]}" || true
echo "==> deploy finished $(date -Is) | log=$LOG_FILE"
