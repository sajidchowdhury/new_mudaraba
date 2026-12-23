#!/bin/bash
# =============================================================================
# fix-nginx-perf.sh — one-shot performance fix for Mudaraba on the VPS
#
# Fixes the issues diagnosed on 2026-12-23:
#   1. No gzip compression on JS/CSS  (login page 676 KB -> ~200 KB, dashboard ~1.6 MB -> ~450 KB)
#   2. No cache headers on /mudaraba/build/ assets (browsers re-downloaded every reload)
#   3. Bare root /mudaraba/ returning 405 (now redirects to /mudaraba/login)
#   4. Verifies PHP opcache is enabled for PHP-FPM
#
# Safety: backs up every file it touches, validates with `nginx -t`,
#         and automatically rolls back if the config test fails.
#
# Run ON the VPS:   sudo bash fix-nginx-perf.sh
# =============================================================================
set -u

# --- sanity checks ------------------------------------------------------------
if [ "$(id -u)" -ne 0 ]; then
    echo "ERROR: please run with sudo:  sudo bash $0"
    exit 1
fi
if ! command -v nginx >/dev/null 2>&1; then
    echo "ERROR: nginx is not installed on this machine?"
    exit 1
fi

STAMP=$(date +%Y%m%d-%H%M%S)
CHANGED=()

# --- locate the site config containing the mudaraba location block -------------
SITE_CONF=$(grep -RlE "location[[:space:]]+/mudaraba" \
    /etc/nginx/sites-enabled/ /etc/nginx/conf.d/ /etc/nginx/nginx.conf 2>/dev/null \
    | grep -v "\.bak" | head -1)
if [ -z "$SITE_CONF" ]; then
    echo "ERROR: could not find the nginx config containing 'location /mudaraba'."
    echo "Send me the output of:  grep -Rl mudaraba /etc/nginx/"
    exit 1
fi
echo "==> Site config found: $SITE_CONF"

# detect the app public path from the existing alias line (fallback to the known path)
APP_PUBLIC=$(grep -oE "alias[[:space:]]+[^;]*mudaraba/public" "$SITE_CONF" | head -1 | awk '{print $2}')
[ -z "$APP_PUBLIC" ] && APP_PUBLIC="/var/www/inventoryos.xyz/mudaraba/public"
echo "==> App public path:  $APP_PUBLIC"

# --- 1/4 gzip compression -------------------------------------------------------
HAS_GZIP_ON=$(nginx -T 2>/dev/null | grep -cE "^[[:space:]]*gzip[[:space:]]+on[[:space:]]*;")
HAS_JS_TYPES=$(nginx -T 2>/dev/null | grep -icE "gzip_types.*javascript")
GZIP_FILE=/etc/nginx/conf.d/zz-mudaraba-perf-gzip.conf

if [ "$HAS_JS_TYPES" -gt 0 ]; then
    echo "1/4 gzip for JS/CSS already configured — skipping"
elif [ "$HAS_GZIP_ON" -gt 0 ]; then
    # Ubuntu enables `gzip on` globally but only compresses text/html by default:
    # add the missing types WITHOUT re-declaring `gzip on` (would be a duplicate)
    cat > "$GZIP_FILE" <<'EOF'
# added by fix-nginx-perf.sh — compression types for Mudaraba assets
gzip_vary on;
gzip_comp_level 6;
gzip_min_length 1024;
gzip_types text/plain text/css text/javascript application/javascript application/x-javascript application/json application/xml image/svg+xml;
EOF
    CHANGED+=("$GZIP_FILE")
    echo "1/4 added missing gzip types -> $GZIP_FILE"
else
    cat > "$GZIP_FILE" <<'EOF'
# added by fix-nginx-perf.sh — compression for Mudaraba assets
gzip on;
gzip_vary on;
gzip_comp_level 6;
gzip_min_length 1024;
gzip_types text/plain text/css text/javascript application/javascript application/x-javascript application/json application/xml image/svg+xml;
EOF
    CHANGED+=("$GZIP_FILE")
    echo "1/4 enabled gzip -> $GZIP_FILE"
fi

# --- 2/4 root redirect + build asset caching ------------------------------------
cp -a "$SITE_CONF" "${SITE_CONF}.bak-$STAMP"
echo "==> Backup: ${SITE_CONF}.bak-$STAMP"

if grep -q "mudaraba perf fix" "$SITE_CONF"; then
    echo "2/4 perf fix already present in $SITE_CONF — skipping insert"
else
    BUILD_HAS_CACHE=$(nginx -T 2>/dev/null | grep -cE "location[[:space:]]+/mudaraba/build")
    awk -v addbuild="$BUILD_HAS_CACHE" -v stamp="$STAMP" -v pub="$APP_PUBLIC" '
        BEGIN { done = 0 }
        /^[[:space:]]*location[[:space:]]+\/mudaraba\/?[[:space:]]*\{/ && done == 0 {
            print "    # --- mudaraba perf fix " stamp " ---"
            print "    location = /mudaraba  { return 301 /mudaraba/login; }"
            print "    location = /mudaraba/ { return 301 /mudaraba/login; }"
            print ""
            if (addbuild == 0) {
                print "    location /mudaraba/build/ {"
                print "        alias " pub "/build/;"
                print "        expires 1y;"
                print "        add_header Cache-Control \"public, immutable\";"
                print "    }"
                print ""
            }
            done = 1
        }
        { print }
    ' "$SITE_CONF" > "${SITE_CONF}.tmp" && mv "${SITE_CONF}.tmp" "$SITE_CONF"

    if grep -q "mudaraba perf fix" "$SITE_CONF"; then
        CHANGED+=("$SITE_CONF")
        MSG="2/4 inserted root redirect"
        [ "$BUILD_HAS_CACHE" = 0 ] && MSG="$MSG + build asset caching"
        echo "$MSG -> $SITE_CONF"
    else
        echo "2/4 WARNING: could not find the insertion point (unusual location syntax)."
        echo "   Restoring backup — the redirect/build-cache blocks must be added manually."
        cp -a "${SITE_CONF}.bak-$STAMP" "$SITE_CONF"
    fi
fi

# --- 3/4 validate + reload (auto-rollback on failure) ---------------------------
if nginx -t > "/tmp/nginx-t-$STAMP.log" 2>&1; then
    systemctl reload nginx && echo "3/4 nginx config OK — reloaded"
else
    echo "3/4 nginx -t FAILED — rolling back. Error details:"
    cat "/tmp/nginx-t-$STAMP.log"
    rm -f "$GZIP_FILE" 2>/dev/null
    cp -a "${SITE_CONF}.bak-$STAMP" "$SITE_CONF"
    nginx -t >/dev/null 2>&1 && systemctl reload nginx
    echo "Rollback complete — nothing broken. Send me the error above."
    exit 1
fi

# --- 4/4 opcache check for PHP-FPM ------------------------------------------------
for FPM_DIR in /etc/php/*/fpm; do
    [ -d "$FPM_DIR/conf.d" ] || continue
    VER=$(basename "$(dirname "$FPM_DIR")")
    if grep -rqsE "opcache\.enable[[:space:]]*=[[:space:]]*0" "$FPM_DIR/conf.d" 2>/dev/null; then
        echo "opcache.enable=0 found for PHP $VER (fpm) — enabling"
        echo "opcache.enable=1" > "$FPM_DIR/conf.d/zz-mudaraba-opcache.ini"
        systemctl reload "php${VER}-fpm" 2>/dev/null && CHANGED+=("$FPM_DIR/conf.d/zz-mudaraba-opcache.ini")
    else
        echo "4/4 opcache OK for PHP $VER (fpm)"
    fi
done

# --- 5/5 verify compression from inside the server --------------------------------
JS=$(ls "$APP_PUBLIC"/build/assets/*.js 2>/dev/null | head -1)
if [ -n "$JS" ]; then
    REL="/mudaraba/build/assets/$(basename "$JS")"
    echo ""
    echo "==> Verification (internal request): $REL"
    OUT=$(curl -skI --resolve inventoryos.xyz:443:127.0.0.1 \
              -H "Accept-Encoding: gzip, br" \
              --max-time 10 "https://inventoryos.xyz$REL" 2>/dev/null)
    if [ -n "$OUT" ]; then
        echo "$OUT" | grep -iE "^HTTP|content-encoding|content-length|cache-control" || echo "$OUT" | head -5
    else
        echo "    (internal curl failed — test from your browser instead)"
    fi
    echo "    ^ expect: content-encoding: gzip (or br) + cache-control: public, immutable"
fi

echo ""
echo "==================================================="
echo "  Done. Files changed:"
for c in "${CHANGED[@]}"; do echo "    - $c"; done
echo "  Backup: ${SITE_CONF}.bak-$STAMP"
echo "  Rollback if ever needed:"
echo "    sudo cp -a ${SITE_CONF}.bak-$STAMP $SITE_CONF"
echo "    sudo rm -f $GZIP_FILE"
echo "    sudo nginx -t && sudo systemctl reload nginx"
echo "==================================================="
