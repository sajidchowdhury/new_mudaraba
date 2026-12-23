#!/bin/bash
# =============================================================================
# fix-nginx-perf.sh — one-shot performance fix for Mudaraba on the VPS  (v2)
#
# Fixes the issues diagnosed on 2026-12-23:
#   1. No gzip compression            (login 676 KB -> ~200 KB, dashboard ~1.6 MB -> ~450 KB)
#   2. No cache headers on /mudaraba/build/ assets (re-downloaded on every reload)
#   3. Bare /mudaraba returning 405   (now redirects to /mudaraba/login)
#   4. PHP opcache for PHP-FPM        (enabled only if it was explicitly off)
#
# Hygiene — nothing piles up on your server:
#   * Backup goes to /tmp ONLY:  /tmp/mudaraba-nginx-backup-<time>/
#   * Backup is DELETED AUTOMATICALLY after success
#     (run with --keep-backup if you ever want it kept)
#   * If `nginx -t` fails, the script reverts everything by itself and keeps
#     that backup only so you can see what happened
#   * Nothing is written into /var/www/... — your project folder stays clean
#
# Run ON the VPS (from anywhere; /tmp is the best place):
#   cd /tmp
#   curl -fsSL -o fix-nginx-perf.sh \
#     https://raw.githubusercontent.com/sajidchowdhury/new_mudaraba/main/fix-nginx-perf.sh
#   sudo bash fix-nginx-perf.sh
#
# Undo by hand anytime (instructions are printed again at the end).
# =============================================================================
set -u

KEEP_BACKUP=0
for a in "$@"; do
    case "$a" in
        --keep-backup) KEEP_BACKUP=1 ;;
        *) echo "Unknown option: $a (supported: --keep-backup)"; exit 1 ;;
    esac
done

# --- hidden knobs used only by automated tests (ignore these) ------------------
NGINX_BASE="${MUDARABA_TEST_NGINX_BASE:-/etc/nginx}"
PHP_BASE="${MUDARABA_TEST_PHP_BASE:-/etc/php}"
TEST_MODE=0
[ -n "${MUDARABA_TEST_NGINX_BASE:-}" ] && TEST_MODE=1

dump_config() {
    if [ "$TEST_MODE" -eq 1 ]; then
        [ -n "${MUDARABA_TEST_DUMP:-}" ] && cat "$MUDARABA_TEST_DUMP"
        return 0
    fi
    nginx -T 2>/dev/null
}

validate() {
    if [ "$TEST_MODE" -eq 1 ]; then
        if [ -n "${MUDARABA_TEST_VALIDATE:-}" ]; then bash -c "$MUDARABA_TEST_VALIDATE"; return $?; fi
        return 0
    fi
    nginx -t 2> "$NGINX_T_LOG"
}

reload_nginx() {
    if [ "$TEST_MODE" -eq 1 ]; then echo "    (test mode: would run systemctl reload nginx)"; return 0; fi
    systemctl reload nginx
}

# --- sanity checks --------------------------------------------------------------
if [ "$TEST_MODE" -eq 0 ]; then
    if [ "$(id -u)" -ne 0 ]; then
        echo "ERROR: please run with sudo:  sudo bash $0"
        exit 1
    fi
    if ! command -v nginx >/dev/null 2>&1; then
        echo "ERROR: nginx is not installed on this machine?"
        exit 1
    fi
fi

STAMP=$(date +%Y%m%d-%H%M%S)
NGINX_T_LOG="/tmp/mudaraba-nginx-t-$STAMP.log"
CNT_FILE="/tmp/mudaraba-inserted-$STAMP"
CHANGED=()
BACKUP_DIR="/tmp/mudaraba-nginx-backup-$STAMP"

# --- locate the site config containing the mudaraba location block ---------------
SITE_CONF=$(grep -RlE "location[[:space:]]+/mudaraba" \
    "$NGINX_BASE/sites-enabled/" "$NGINX_BASE/conf.d/" "$NGINX_BASE/nginx.conf" 2>/dev/null \
    | grep -v "\.bak" | head -1)
if [ -z "$SITE_CONF" ]; then
    echo "ERROR: could not find the nginx config containing 'location /mudaraba'."
    echo "Send me the output of:  grep -Rl mudaraba $NGINX_BASE/"
    exit 1
fi
# always edit the REAL file, never the symlink in sites-enabled/
REAL_SITE_CONF=$(readlink -f "$SITE_CONF")
echo "==> Site config found: $SITE_CONF"
[ "$REAL_SITE_CONF" != "$SITE_CONF" ] && echo "    (editing the real file: $REAL_SITE_CONF)"

# detect the app public path from an existing alias line (fallback to known path)
APP_PUBLIC=$(grep -oE "alias[[:space:]]+[^;]*mudaraba/public" "$REAL_SITE_CONF" | head -1 | awk '{print $2}')
[ -z "$APP_PUBLIC" ] && APP_PUBLIC="/var/www/inventoryos.xyz/mudaraba/public"
echo "==> App public path:  $APP_PUBLIC"
echo ""

# --- 1/4 gzip compression (http level — helps every site on this server) ---------
mkdir -p "$NGINX_BASE/conf.d"
HAS_GZIP_ON=$(dump_config | grep -cE "^[[:space:]]*gzip[[:space:]]+on[[:space:]]*;" || true)
HAS_JS_TYPES=$(dump_config | grep -icE "gzip_types.*javascript" || true)
GZIP_FILE="$NGINX_BASE/conf.d/zz-mudaraba-perf-gzip.conf"

if [ "$HAS_JS_TYPES" -gt 0 ]; then
    echo "1/4 gzip for JS/CSS already configured — skipping"
elif [ "$HAS_GZIP_ON" -gt 0 ]; then
    # `gzip on` exists globally but only text/html gets compressed by default:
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

# --- 2/4 root redirect + build asset caching (inside every server block) ---------
mkdir -p "$BACKUP_DIR"
cp -a "$REAL_SITE_CONF" "$BACKUP_DIR/$(basename "$REAL_SITE_CONF")" || {
    echo "ERROR: could not create backup in $BACKUP_DIR — aborting, nothing was changed."
    exit 1
}
echo "==> Backup (temporary, in /tmp): $BACKUP_DIR/$(basename "$REAL_SITE_CONF")"

# point out old leftovers from previous runs (v1 kept backups next to the config)
ls "$NGINX_BASE/sites-enabled/"*.bak-* "$NGINX_BASE/sites-available/"*.bak-* \
   "$NGINX_BASE/conf.d/"*.bak-* 2>/dev/null | while read -r OLD; do
    echo "    NOTE: old backup from a previous run (safe to delete): $OLD"
done

if grep -q "mudaraba perf fix" "$REAL_SITE_CONF"; then
    echo "2/4 perf fix already present in $REAL_SITE_CONF — skipping insert"
else
    BUILD_HAS_CACHE=$(dump_config | grep -cE "location[^{]*[[:space:]]/mudaraba/build" || true)
    awk -v addbuild="$BUILD_HAS_CACHE" -v stamp="$STAMP" -v pub="$APP_PUBLIC" -v cntfile="$CNT_FILE" '
        { lines[NR] = $0 }
        END {
            n = NR
            # pass 1 — find every server block that serves /mudaraba + its insert point
            inb = 0; depth = 0; bs = 0; firstloc = 0; mudloc = 0; qualified = 0
            for (i = 1; i <= n; i++) {
                line = lines[i]
                if (!inb && line ~ /^[ \t]*server[ \t]*[{]/) {
                    inb = 1; depth = 1; bs = i; firstloc = 0; mudloc = 0
                    continue
                }
                if (inb) {
                    if (firstloc == 0 && line ~ /^[ \t]*location[ \t]/) firstloc = i
                    if (mudloc == 0 && line ~ /^[ \t]*location[ \t]/ && line ~ /[Mm]udaraba/) mudloc = i
                    t = line; depth += gsub(/[{]/, "{", t)
                    t = line; depth -= gsub(/[}]/, "}", t)
                    if (depth <= 0) {
                        inb = 0
                        if (mudloc > 0) {
                            qualified++
                            insat[qualified] = mudloc
                        }
                    }
                }
            }
            # pass 2 — emit the file with the perf blocks inserted
            for (k = 1; k <= qualified; k++) insline[insat[k]] = 1
            for (i = 1; i <= n; i++) {
                if (i in insline) {
                    print "    # --- mudaraba perf fix " stamp " ---"
                    print "    location = /mudaraba  { return 301 /mudaraba/login; }"
                    print "    location = /mudaraba/ { return 301 /mudaraba/login; }"
                    print ""
                    if (addbuild + 0 == 0) {
                        print "    location ^~ /mudaraba/build/ {"
                        print "        alias " pub "/build/;"
                        print "        expires 1y;"
                        print "        add_header Cache-Control \"public, immutable\";"
                        print "    }"
                        print ""
                    }
                }
                print lines[i]
            }
            printf "%d\n", qualified > cntfile
            close(cntfile)
        }' "$REAL_SITE_CONF" > "${REAL_SITE_CONF}.tmp"

    if grep -q "mudaraba perf fix" "${REAL_SITE_CONF}.tmp"; then
        mv "${REAL_SITE_CONF}.tmp" "$REAL_SITE_CONF"
        INSERTED=$(cat "$CNT_FILE" 2>/dev/null || echo 1)
        rm -f "$CNT_FILE"
        CHANGED+=("$REAL_SITE_CONF")
        MSG="2/4 inserted root redirect"
        [ "$BUILD_HAS_CACHE" = 0 ] && MSG="$MSG + build asset caching"
        echo "$MSG into $INSERTED server block(s) -> $REAL_SITE_CONF"
    else
        rm -f "${REAL_SITE_CONF}.tmp" "$CNT_FILE"
        echo "2/4 WARNING: no server block serving /mudaraba found — nothing inserted."
        echo "   Restoring backup — the redirect/build-cache blocks must be added manually."
        cp -a "$BACKUP_DIR/$(basename "$REAL_SITE_CONF")" "$REAL_SITE_CONF"
    fi
fi

# --- 3/4 validate + reload (auto-rollback on failure) -----------------------------
if validate; then
    reload_nginx && echo "3/4 nginx config OK — reloaded"
else
    echo "3/4 nginx -t FAILED — rolling back automatically. Error details:"
    cat "$NGINX_T_LOG" 2>/dev/null
    rm -f "$GZIP_FILE" 2>/dev/null
    cp -a "$BACKUP_DIR/$(basename "$REAL_SITE_CONF")" "$REAL_SITE_CONF"
    validate >/dev/null 2>&1 || true
    reload_nginx >/dev/null 2>&1 || true
    echo ""
    echo "Original config restored — nothing is broken."
    echo "Backup kept for inspection: $BACKUP_DIR (delete with: rm -rf $BACKUP_DIR)"
    echo "Send me the nginx error above and I will give you the exact patch."
    exit 1
fi
rm -f "$NGINX_T_LOG" 2>/dev/null

# --- 4/4 opcache check for PHP-FPM -------------------------------------------------
for FPM_DIR in "$PHP_BASE"/*/fpm; do
    [ -d "$FPM_DIR" ] || continue
    VER=$(basename "$(dirname "$FPM_DIR")")
    if [ -f "$FPM_DIR/conf.d/zz-mudaraba-opcache.ini" ]; then
        echo "4/4 opcache already enabled by this script (PHP $VER fpm) — skipping"
    elif grep -rqsE "opcache\.enable[[:space:]]*=[[:space:]]*0" "$FPM_DIR" 2>/dev/null; then
        echo "opcache.enable=0 found for PHP $VER (fpm) — enabling"
        mkdir -p "$FPM_DIR/conf.d"
        echo "opcache.enable=1" > "$FPM_DIR/conf.d/zz-mudaraba-opcache.ini"
        if [ "$TEST_MODE" -eq 1 ]; then
            echo "    (test mode: would reload php${VER}-fpm)"
        else
            systemctl reload "php${VER}-fpm" 2>/dev/null \
                || systemctl restart "php${VER}-fpm" 2>/dev/null \
                || echo "    WARNING: could not reload php${VER}-fpm — run: sudo systemctl restart php${VER}-fpm"
        fi
        CHANGED+=("$FPM_DIR/conf.d/zz-mudaraba-opcache.ini")
    else
        echo "4/4 opcache OK for PHP $VER (fpm)"
    fi
done

# --- 5/5 verify compression + caching from inside the server -----------------------
if [ "$TEST_MODE" -eq 0 ]; then
    JS=$(ls "$APP_PUBLIC"/build/assets/*.js 2>/dev/null | head -1)
    if [ -n "$JS" ]; then
        REL="/mudaraba/build/assets/$(basename "$JS")"
        echo ""
        echo "==> Verification (internal request): $REL"
        OUT=$(curl -skI --resolve inventoryos.xyz:443:127.0.0.1 \
                  -H "Accept-Encoding: gzip, br" \
                  --max-time 10 "https://inventoryos.xyz$REL" 2>/dev/null)
        [ -z "$OUT" ] && OUT=$(curl -sI -H "Accept-Encoding: gzip, br" -H "Host: inventoryos.xyz" \
                  --max-time 10 "http://127.0.0.1$REL" 2>/dev/null)
        if [ -n "$OUT" ]; then
            echo "$OUT" | grep -iE "^HTTP|content-encoding|content-length|cache-control" || echo "$OUT" | head -5
        else
            echo "    (internal curl failed — test from your browser instead)"
        fi
        echo "    ^ expect: content-encoding: gzip (or br) + cache-control: public, immutable"
    fi
    dump_config | grep -q "zz-mudaraba-perf-gzip" || \
        echo "    NOTE: $GZIP_FILE is not loaded by nginx.conf — send me: sudo nginx -T | head -40"
fi

# --- cleanup: backup auto-deleted on success ----------------------------------------
echo ""
echo "==================================================="
echo "  Done. Permanent files (the fix itself):"
for c in "${CHANGED[@]}"; do echo "    - $c"; done
if [ "$KEEP_BACKUP" -eq 1 ]; then
    echo "  Backup kept as requested: $BACKUP_DIR"
    echo "    (delete later with:  rm -rf $BACKUP_DIR)"
else
    rm -rf "$BACKUP_DIR"
    echo "  Backup deleted automatically — server left clean, nothing extra in /tmp."
fi
echo ""
echo "  Rollback by hand (anytime, nothing else needed):"
echo "    1. edit $REAL_SITE_CONF — delete the '# --- mudaraba perf fix' block"
echo "    2. remove these files if they exist:"
echo "       $GZIP_FILE"
for INI in "$PHP_BASE"/*/fpm/conf.d/zz-mudaraba-opcache.ini; do
    [ -f "$INI" ] && echo "       $INI"
done
echo "    3. sudo nginx -t && sudo systemctl reload nginx"
echo "==================================================="
