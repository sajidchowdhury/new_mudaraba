#!/bin/bash
# =============================================================================
# vps-pull-deploy.sh — run this ON the VPS to pull the latest Mudaraba code
#                      from GitHub and bring the site up to date.
#
# Usage (SSH into the VPS first):
#   cd /var/www/inventoryos.com/mudaraba
#   bash vps-pull-deploy.sh
#
# What it does:
#   1. Backs up the production .env (the repo still ships a dev .env!)
#   2. Turns the folder into a git repo if it isn't one (deployment was a
#      file upload), then force-syncs the working tree to origin/main
#   3. Restores the production .env
#   4. composer install (production deps)
#   5. php artisan migrate --force  (creates the investor_code column if missing)
#   6. Rebuilds config/route/view caches (frontend assets are committed in
#      public/build, so npm build is NOT needed)
#   7. Fixes storage permissions
# =============================================================================
set -euo pipefail

APP_DIR="$(pwd)"   # run this script from inside the app folder (e.g. /var/www/inventoryos.xyz/mudaraba)
REPO="https://github.com/sajidchowdhury/new_mudaraba.git"
BRANCH="main"

cd "$APP_DIR"

echo "==> Current state:"
git log --oneline -1 2>/dev/null || echo "    (not a git repo yet)"
echo "    APP_DIR: $APP_DIR"

# -- 1. Back up production .env ------------------------------------------------
ENV_BAK="/root/mudaraba.env.backup.$(date +%Y%m%d-%H%M%S)"
[ -w /root ] || ENV_BAK="/tmp/mudaraba.env.backup.$(date +%Y%m%d-%H%M%S)"
if [ -f .env ]; then
    cp -a .env "$ENV_BAK"
    echo "==> 1/7 .env backed up to $ENV_BAK"
else
    echo "==> 1/7 WARNING: no .env found — will use .env.production after pull"
fi

# -- 2. Sync code to origin/main -----------------------------------------------
if [ ! -d .git ]; then
    git init -q
    git remote add origin "$REPO" || true
    echo "==> 2/7 Initialized git repo (deployment was a file upload)"
fi
git remote set-url origin "$REPO" 2>/dev/null || git remote add origin "$REPO"
# Shallow fetch: only the latest snapshot (~40 MB), not the whole history
git fetch --depth=1 origin "$BRANCH"
# Force-switch local branch to origin/main. Untracked files survive; tracked
# files (including the repo's dev .env) get overwritten -> restored in step 3.
git checkout -f -B "$BRANCH" "origin/$BRANCH"
echo "==> 2/7 Code synced to: $(git log --oneline -1)"

# -- 3. Restore production .env --------------------------------------------------
if [ -f "$ENV_BAK" ]; then
    cp -a "$ENV_BAK" .env
    echo "==> 3/7 Production .env restored"
elif [ -f .env.production ]; then
    cp .env.production .env
    php artisan key:generate --force
    echo "==> 3/7 .env created from .env.production + new APP_KEY"
fi

# -- 4. Composer -----------------------------------------------------------------
echo "==> 4/7 composer install"
composer install --no-dev --optimize-autoloader --no-interaction

# -- 5. Migrations ----------------------------------------------------------------
echo "==> 5/7 Running migrations (investor_code column, if missing)"
php artisan migrate --force

# -- 6. Caches ----------------------------------------------------------------------
echo "==> 6/7 Rebuilding caches"
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan storage:link >/dev/null 2>&1 || true

# -- 7. Permissions ------------------------------------------------------------------
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true
chmod -R 775 storage bootstrap/cache 2>/dev/null || true
echo "==> 7/7 Permissions fixed"

echo ""
echo "==================================================="
echo "  Done. Now running: $(git log --oneline -1)"
echo "  Check: https://inventoryos.xyz/mudaraba"
echo "  The Investors list/edit/view pages should now"
echo "  show the Code column/field, and all links fixed."
echo "==================================================="
