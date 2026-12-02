#!/usr/bin/env bash
#
# Production deploy for Turbo Tenant (CloudPanel server, git pull in place).
#
# Run from the project directory as the SSH/code user (central_control):
#
#   ./deploy.sh              pull the current branch, then run every release step
#   ./deploy.sh --no-pull    skip git; run the release steps on the code already here
#   ./deploy.sh --build      force a frontend rebuild even if no frontend file changed
#   ./deploy.sh --down       put the site in maintenance mode during migrations
#
# What it does, in order (docs/dev/ops/production-server.md explains each step):
#   1. discard server-side changes to old generated files, git pull --ff-only, re-run the new script
#   2. restore the public/tenant-storage and tenant-storage symlinks (-> ../storage)
#   3. composer install
#   4. npm ci + npm run build, only when frontend files changed (or --build / no build yet)
#   5. migrate, tenants:migrate, tenants:plugin:migrate
#   6. plugin:discover, optimize:clear, optimize
#   7. queue:restart
#   8. make files created by this run group-writable for the web user
#   9. checks: /up returns 200, scheduler cron present, APP_DEBUG off, failed jobs count
#
# The SSH user and the PHP-FPM user are different accounts that share a group, so the
# whole script runs with umask 007: every file it creates stays writable by the site.

set -Eeuo pipefail
umask 007

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$APP_DIR"

PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
NPM_BIN="${NPM_BIN:-npm}"
STATE_DIR="$APP_DIR/storage/app/deploy"
LOCK_FILE="$STATE_DIR/deploy.lock"
FRONTEND_STATE="$STATE_DIR/frontend-commit"

# Old generated files that may still be tracked on the server's commit; reset before a pull.
GENERATED_PATHS=(bootstrap/cache/packages.php bootstrap/cache/services.php)

# Tracked in git with a developer's Windows target; on the server it must stay ../storage and
# keep the web user as owner (nginx disable_symlinks if_not_owner). Never reset or recreate it
# when it is already right: this user cannot chown it back, and images 404 until root does.
TRACKED_LINK=public/tenant-storage

# Changes under these paths need a new frontend build.
FRONTEND_PATHS=(resources/js resources/css package.json package-lock.json vite.config.js
    tsconfig.json tailwind.config.js postcss.config.js components.json)

DO_PULL=1
FORCE_BUILD=0
USE_DOWN=0
for arg in "$@"; do
    case "$arg" in
        --no-pull) DO_PULL=0 ;;
        --build) FORCE_BUILD=1 ;;
        --down) USE_DOWN=1 ;;
        -h | --help)
            sed -n '2,25p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *)
            echo "Unknown option: $arg (see ./deploy.sh --help)" >&2
            exit 2
            ;;
    esac
done

if [[ -t 1 ]]; then
    C_STEP=$'\e[1;36m' C_OK=$'\e[32m' C_WARN=$'\e[33m' C_ERR=$'\e[31m' C_OFF=$'\e[0m'
else
    C_STEP='' C_OK='' C_WARN='' C_ERR='' C_OFF=''
fi
WARNINGS=()
step() { printf '\n%s==> %s%s\n' "$C_STEP" "$*" "$C_OFF"; }
ok() { printf '%s    %s%s\n' "$C_OK" "$*" "$C_OFF"; }
warn() {
    printf '%s    WARNING: %s%s\n' "$C_WARN" "$*" "$C_OFF"
    WARNINGS+=("$*")
}
artisan() { "$PHP_BIN" artisan "$@" --no-interaction; }

SITE_DOWN=0
on_error() {
    local code=$?
    printf '\n%sDeploy FAILED (exit %s) at line %s: %s%s\n' "$C_ERR" "$code" "$1" "$2" "$C_OFF" >&2
    if [[ $SITE_DOWN -eq 1 ]]; then
        printf '%sThe site is still in maintenance mode. Fix the problem, then run: php artisan up%s\n' "$C_ERR" "$C_OFF" >&2
    fi
    exit "$code"
}
trap 'on_error $LINENO "$BASH_COMMAND"' ERR

if [[ $EUID -eq 0 ]]; then
    echo "Do not run deploy.sh as root: files it creates would be owned by root and the site could not write them." >&2
    exit 1
fi

mkdir -p "$STATE_DIR"

# One deploy at a time. The lock is released when the process (or its exec'ed copy) exits.
if [[ -z "${DEPLOY_LOCK_HELD:-}" ]]; then
    exec 9>"$LOCK_FILE"
    if ! flock -n 9; then
        echo "Another deploy is running (lock: $LOCK_FILE)." >&2
        exit 1
    fi
    export DEPLOY_LOCK_HELD=1
fi

START_TS=$(date +%s)

# ---------------------------------------------------------------------------
# 1. Pull
# ---------------------------------------------------------------------------
if [[ $DO_PULL -eq 1 ]]; then
    step "1. git pull"
    BRANCH=$(git rev-parse --abbrev-ref HEAD)
    if [[ "$BRANCH" == "HEAD" ]]; then
        echo "Detached HEAD: check out the production branch first." >&2
        exit 1
    fi

    # Tell git to leave the server's tenant-storage link alone (no reset, no "modified").
    if git ls-files --error-unmatch "$TRACKED_LINK" >/dev/null 2>&1; then
        git update-index --skip-worktree "$TRACKED_LINK"
    fi

    # Check for real local edits first, so a refused pull leaves the server untouched.
    EXCLUDES=(":(exclude)$TRACKED_LINK")
    for path in "${GENERATED_PATHS[@]}"; do EXCLUDES+=(":(exclude)$path"); done
    DIRTY=$(git status --porcelain --untracked-files=no -- . "${EXCLUDES[@]}")
    if [[ -n "$DIRTY" ]]; then
        echo "Tracked files have local changes, so the pull could overwrite or conflict with them:" >&2
        echo "$DIRTY" >&2
        echo "Commit them in the repository, or discard them with: git checkout -- <file>" >&2
        exit 1
    fi

    for path in "${GENERATED_PATHS[@]}"; do
        if git ls-files --error-unmatch "$path" >/dev/null 2>&1 && ! git diff --quiet -- "$path"; then
            git checkout -- "$path"
            ok "reset server-side change to $path"
        fi
    done

    BEFORE=$(git rev-parse HEAD)
    git pull --ff-only origin "$BRANCH"
    AFTER=$(git rev-parse HEAD)
    if [[ "$BEFORE" == "$AFTER" ]]; then
        ok "already up to date on $BRANCH ($(git log -1 --format='%h %s'))"
    else
        ok "$BRANCH: ${BEFORE:0:7} -> ${AFTER:0:7}"
        git --no-pager log --oneline "$BEFORE..$AFTER" | head -20 | sed 's/^/      /'
    fi

    # The pull may have changed this script: run the new copy for the remaining steps.
    ARGS=(--no-pull)
    [[ $FORCE_BUILD -eq 1 ]] && ARGS+=(--build)
    [[ $USE_DOWN -eq 1 ]] && ARGS+=(--down)
    exec bash "$APP_DIR/deploy.sh" "${ARGS[@]}"
fi

COMMIT=$(git rev-parse HEAD)
echo "Deploying $(git rev-parse --abbrev-ref HEAD) at $(git log -1 --format='%h %s')"

# ---------------------------------------------------------------------------
# 2. Tenant storage symlinks
# ---------------------------------------------------------------------------
step "2. tenant-storage symlinks"
mkdir -p bootstrap/cache
STORAGE_OWNER=$(stat -c %U storage)
for link in "$TRACKED_LINK" tenant-storage; do
    if [[ "$(readlink "$link" 2>/dev/null || true)" != "../storage" ]]; then
        if [[ -e "$link" && ! -L "$link" ]]; then
            echo "$link exists and is not a symlink; fix it by hand." >&2
            exit 1
        fi
        ln -sfn ../storage "$link"
        ok "$link -> ../storage (recreated)"
    else
        ok "$link -> ../storage"
    fi
    LINK_OWNER=$(stat -c %U "$link")
    if [[ "$LINK_OWNER" != "$STORAGE_OWNER" ]]; then
        warn "$link is owned by $LINK_OWNER but storage/ by $STORAGE_OWNER: nginx refuses the link and every tenant image is a 404 unless the vhost has 'disable_symlinks off;'. Fix as root:
      chown -h $STORAGE_OWNER:$STORAGE_OWNER $APP_DIR/$link"
    fi
done

# ---------------------------------------------------------------------------
# 3. PHP dependencies
# ---------------------------------------------------------------------------
step "3. composer install"
# Dev packages stay installed on purpose: creating a store runs DatabaseSeeder, which uses
# model factories (Faker). Debugbar only switches on when APP_DEBUG=true.
"$COMPOSER_BIN" install --optimize-autoloader --no-interaction --no-progress

# ---------------------------------------------------------------------------
# 4. Frontend build (only when needed)
# ---------------------------------------------------------------------------
step "4. frontend"
NEED_BUILD=0
NEED_NPM_CI=0
LAST_BUILT=$(cat "$FRONTEND_STATE" 2>/dev/null || true)
if [[ $FORCE_BUILD -eq 1 ]]; then
    NEED_BUILD=1
    reason="--build"
elif [[ ! -f public/build/manifest.json ]]; then
    NEED_BUILD=1
    reason="public/build/manifest.json is missing"
elif [[ -z "$LAST_BUILT" ]] || ! git cat-file -e "${LAST_BUILT}^{commit}" 2>/dev/null; then
    NEED_BUILD=1
    reason="no record of the last built commit"
elif [[ -n "$(git diff --name-only "$LAST_BUILT" "$COMMIT" -- "${FRONTEND_PATHS[@]}")" ]]; then
    NEED_BUILD=1
    reason="frontend files changed since ${LAST_BUILT:0:7}"
fi

if [[ $NEED_BUILD -eq 1 ]]; then
    if [[ ! -d node_modules ]]; then
        NEED_NPM_CI=1
    elif [[ -z "$LAST_BUILT" ]] || ! git cat-file -e "${LAST_BUILT}^{commit}" 2>/dev/null; then
        NEED_NPM_CI=1
    elif [[ -n "$(git diff --name-only "$LAST_BUILT" "$COMMIT" -- package.json package-lock.json)" ]]; then
        NEED_NPM_CI=1
    fi
    ok "building: $reason"
    if [[ $NEED_NPM_CI -eq 1 ]]; then
        PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 "$NPM_BIN" ci --no-audit --no-fund
    fi
    "$NPM_BIN" run build
    echo "$COMMIT" >"$FRONTEND_STATE"
    ok "frontend built"
else
    ok "no frontend changes since ${LAST_BUILT:0:7}; skipped (use --build to force)"
fi

# ---------------------------------------------------------------------------
# 5. Migrations (all three scopes)
# ---------------------------------------------------------------------------
if [[ $USE_DOWN -eq 1 ]]; then
    step "maintenance mode on"
    artisan down --retry=15
    SITE_DOWN=1
fi

step "5. migrations"
artisan migrate --force
artisan tenants:migrate --force
# Plugin migrations are NOT run by tenants:migrate. Forgetting this broke POS orders on 2026-11-21.
artisan tenants:plugin:migrate --force

# ---------------------------------------------------------------------------
# 6. Plugin manifest and caches
# ---------------------------------------------------------------------------
step "6. plugin manifest and caches"
artisan plugin:discover
artisan optimize:clear
if ! artisan optimize; then
    # A cache that fails to build must not leave a half-written cache behind.
    artisan optimize:clear
    warn "php artisan optimize failed, so the site runs without config/route caches. Fix the error above and run: php artisan optimize"
fi

if [[ $SITE_DOWN -eq 1 ]]; then
    step "maintenance mode off"
    artisan up
    SITE_DOWN=0
fi

# ---------------------------------------------------------------------------
# 7. Queue workers
# ---------------------------------------------------------------------------
step "7. queue:restart"
# Supervisor restarts the workers once they finish their current job.
artisan queue:restart

# ---------------------------------------------------------------------------
# 8. Permissions for the web user
# ---------------------------------------------------------------------------
step "8. permissions"
ME=$(id -un)
PERM_DIRS=()
for d in storage bootstrap/cache public/build public/vendor; do
    if [[ -d "$d" ]]; then PERM_DIRS+=("$d"); fi
done
FIXED=0
if [[ ${#PERM_DIRS[@]} -gt 0 ]]; then
    FIXED=$(find "${PERM_DIRS[@]}" -user "$ME" \( -type d ! -perm -g=rwx -o -type f ! -perm -g=rw \) -print 2>/dev/null | wc -l || true)
    find "${PERM_DIRS[@]}" -user "$ME" -type d ! -perm -g=rwx -exec chmod g+rwx {} + 2>/dev/null || true
    find "${PERM_DIRS[@]}" -user "$ME" -type f ! -perm -g=rw -exec chmod g+rw {} + 2>/dev/null || true
fi
ok "made $FIXED file(s) group-writable"

# ---------------------------------------------------------------------------
# 9. Checks
# ---------------------------------------------------------------------------
step "9. checks"
APP_URL_CHECK="${DEPLOY_CHECK_URL:-https://central-control.turbosoftspace.com/up}"
HTTP_CODE=$(curl -sk -o /dev/null -w '%{http_code}' --max-time 20 "$APP_URL_CHECK" || echo 000)
if [[ "$HTTP_CODE" == "200" ]]; then
    ok "$APP_URL_CHECK -> 200"
else
    warn "$APP_URL_CHECK returned $HTTP_CODE (expected 200). Check storage/logs/laravel.log"
fi

if crontab -l 2>/dev/null | grep -q "$APP_DIR.*schedule:run\|schedule:run.*$APP_DIR"; then
    ok "scheduler cron is installed"
else
    warn "no cron runs schedule:run, so payments:reconcile, pos:alert-stuck-orders and scheduled notifications never run. Add with 'crontab -e':
      * * * * * cd $APP_DIR && umask 007 && $PHP_BIN artisan schedule:run >> /dev/null 2>&1"
fi

if grep -qiE '^APP_DEBUG=(true|1)\s*$' .env; then
    warn "APP_DEBUG=true in .env: customers see error details and the debug bar. Set APP_DEBUG=false, then run: php artisan optimize"
else
    ok "APP_DEBUG is off"
fi

FAILED_JOBS=$(artisan tinker --execute="echo \Illuminate\Support\Facades\DB::table('failed_jobs')->count();" 2>/dev/null | tail -1 || true)
if [[ "$FAILED_JOBS" =~ ^[0-9]+$ ]]; then
    if [[ "$FAILED_JOBS" -gt 0 ]]; then
        ok "failed_jobs has $FAILED_JOBS row(s): if the number grows after this deploy, run php artisan queue:failed"
    else
        ok "no failed jobs"
    fi
fi

trap - ERR
ELAPSED=$(($(date +%s) - START_TS))
printf '\n%sDeploy finished in %ss at %s.%s\n' "$C_OK" "$ELAPSED" "$(git log -1 --format='%h %s')" "$C_OFF"
if [[ ${#WARNINGS[@]} -gt 0 ]]; then
    printf '%s%s warning(s), see above.%s\n' "$C_WARN" "${#WARNINGS[@]}" "$C_OFF"
fi
