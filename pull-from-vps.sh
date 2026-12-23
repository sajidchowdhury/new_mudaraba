#!/bin/bash
# =============================================================================
# pull-from-vps.sh — run this on YOUR computer (not the VPS) to pull a full
#                    backup from the VPS: database dump + code snapshot.
#
# Usage:
#   VPS_HOST=root@103.148.14.22 bash pull-from-vps.sh
#
# Requirements on your computer: ssh, scp, rsync, pg_dump installed on VPS.
# =============================================================================
set -euo pipefail

VPS_HOST="${VPS_HOST:-root@103.148.14.22}"
APP_DIR="${APP_DIR:-/var/www/inventoryos.com/mudaraba}"
STAMP="$(date +%Y%m%d-%H%M%S)"
OUT_DIR="mudaraba-vps-backup-$STAMP"

mkdir -p "$OUT_DIR"
echo "==> Backing up $VPS_HOST:$APP_DIR -> $OUT_DIR/"

echo "==> 1/3 Dumping production database (reads DB_* from the VPS .env)..."
ssh "$VPS_HOST" "cd $APP_DIR && set -a && . ./.env && set +a && \
  PGPASSWORD=\$DB_PASSWORD pg_dump -Fc -h \${DB_HOST:-127.0.0.1} -U \$DB_USERNAME \$DB_DATABASE \
  > /tmp/mudaraba-db-$STAMP.dump && ls -lh /tmp/mudaraba-db-$STAMP.dump"

scp -q "$VPS_HOST:/tmp/mudaraba-db-$STAMP.dump" "$OUT_DIR/database.dump"
ssh "$VPS_HOST" "rm -f /tmp/mudaraba-db-$STAMP.dump"
echo "    saved: $OUT_DIR/database.dump"

echo "==> 2/3 Snapshotting application code (without vendor/node_modules/logs)..."
rsync -az \
  --exclude 'node_modules/' \
  --exclude 'vendor/' \
  --exclude 'storage/logs/' \
  --exclude 'storage/framework/cache/' \
  --exclude 'public/build/' \
  "$VPS_HOST:$APP_DIR/" "$OUT_DIR/code/"
echo "    saved: $OUT_DIR/code/"

echo "==> 3/3 Saving VPS .env (contains secrets — keep this folder safe)..."
scp -q "$VPS_HOST:$APP_DIR/.env" "$OUT_DIR/env-from-vps.txt" || echo "    (no .env found)"

echo ""
echo "Backup complete: $OUT_DIR/"
echo "  - database.dump   (restore with: pg_restore -Fc -d <db> database.dump)"
echo "  - code/           (server code snapshot)"
echo "  - env-from-vps.txt"
