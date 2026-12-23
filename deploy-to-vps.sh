#!/bin/bash
# =============================================================================
# deploy-to-vps.sh — run this ON the VPS after uploading the deploy folder
#
# Usage:
#   cd /var/www/inventoryos.com/mudaraba
#   bash deploy-to-vps.sh
#
# This script:
#   1. Installs PHP dependencies (composer install --no-dev)
#   2. Installs Node dependencies (npm install)
#   3. Builds frontend assets (npm run build)
#   4. Creates .env from .env.production
#   5. Generates APP_KEY
#   6. Creates storage symlink
#   7. Runs migrations
#   8. Seeds the database (clean start — empty state)
#   9. Caches config + routes
#  10. Fixes permissions
# =============================================================================
set -e

echo "=== Mudaraba VPS Deployment ==="
echo ""

# Check we're in the right directory
if [ ! -f "artisan" ]; then
    echo "ERROR: artisan not found. Run this script from the mudaraba project root."
    exit 1
fi

# 1. Composer install (production, no dev dependencies)
echo "=== 1/10: Installing PHP dependencies ==="
composer install --no-dev --optimize-autoloader --no-interaction

# 2. npm install
echo "=== 2/10: Installing Node dependencies ==="
npm install --omit=dev

# 3. Build frontend assets
echo "=== 3/10: Building frontend assets ==="
npm run build

# 4. Create .env from production template
echo "=== 4/10: Setting up .env ==="
if [ ! -f ".env" ]; then
    cp .env.production .env
    echo "  .env created from .env.production — EDIT IT with your DB credentials!"
else
    echo "  .env already exists — keeping existing config"
fi

# 5. Generate APP_KEY
echo "=== 5/10: Generating APP_KEY ==="
php artisan key:generate --force

# 6. Storage symlink
echo "=== 6/10: Creating storage symlink ==="
php artisan storage:link

# 7. Run migrations
echo "=== 7/10: Running migrations ==="
php artisan migrate --force

# 8. Seed (clean start — empty state, 0 balances)
echo "=== 8/10: Seeding database (clean start) ==="
php artisan db:seed --force --class=CleanStartSeeder

# 9. Cache config + routes
echo "=== 9/10: Caching config + routes ==="
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 10. Fix permissions
echo "=== 10/10: Fixing permissions ==="
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache

echo ""
echo "═══════════════════════════════════════════════════"
echo "  ✅ Deployment complete!"
echo ""
echo "  Next steps:"
echo "  1. Edit .env with your database credentials:"
echo "     nano .env"
echo "  2. Re-run config cache after editing .env:"
echo "     php artisan config:cache"
echo "  3. Add the Nginx subfolder config (see nginx-subfolder.conf)"
echo "  4. Reload Nginx:"
echo "     sudo systemctl reload nginx"
echo ""
echo "  Login: E0001 / Mudaraba@2026"
echo "  URL: https://inventoryos.com/mudaraba"
echo "═══════════════════════════════════════════════════"
