#!/bin/sh
# Mudaraba bootstrap for the app container.
# Runs before php-fpm on every boot; all steps are idempotent.
#
# BOOT POLICY (since 2027-01-02): every step below is BEST-EFFORT. A failed
# composer install, unreachable PostgreSQL, or a failing migration/seed is
# logged loudly with an "[mudaraba] !!!" banner but NEVER exits the container
# — php-fpm always starts. That matters because with the old `set -e` script:
#   - the container died before php-fpm ran, and with `restart:
#     unless-stopped` it became an endless crash-loop,
#   - nginx then answered every request with an opaque 502 Bad Gateway
#     (nginx up, app upstream dead), and
#   - a crash-looping container accepts no `docker compose exec`, so the
#     only way to even see the error was `docker compose logs app`.
# Now a bootstrap failure surfaces as a real Laravel error page + logs, and
# the container can be repaired live:
#   docker compose logs app                          # the failing step + error
#   docker compose exec app php artisan migrate --force   # retry after fixing
#   docker compose restart app                       # re-run the bootstrap

BOOT_ERRORS=0

note() { echo "[mudaraba] $*"; }
warn() { echo "[mudaraba] !!! $*" >&2; }

# Record a bootstrap failure without stopping the container.
boot_failed() {
    BOOT_ERRORS=$((BOOT_ERRORS + 1))
    warn "$1"
    warn "php-fpm will still start so you can inspect and repair; after fixing:"
    warn "    docker compose exec app php artisan migrate --force   (or the step above)"
    warn "    docker compose restart app"
}

cd /var/www/html || exit 1

echo "[mudaraba] entrypoint: starting..."

# ---------------------------------------------------------------- .env
if [ ! -f .env ]; then
    if cp .env.example .env; then
        note "created .env from .env.example"
    else
        boot_failed "could not create .env from .env.example (read-only repo?)"
    fi
fi
# DB_* real environment variables (set by docker-compose.yml) override the
# .env file, so SQLite defaults in .env.example never win inside Docker.

# ------------------------------------------------------- composer install
# vendor/ is a named volume (see docker-compose.yml) — it lives inside the
# Docker VM filesystem so the ~10k dependency files never cross the bind
# mount on every request. The volume mount point ALWAYS exists (docker
# creates it), even when empty, so check for the autoloader, not the dir.
# Reinstall not only when vendor is missing but also when composer.lock
# changed since the volume was last populated — a stale vendor tree after
# `git pull` fatals with "class not found" on boot.
LOCK_SHA="$(sha256sum composer.lock 2>/dev/null | cut -d' ' -f1)"
LOCK_MARKER="vendor/.mudaraba-composer-lock.sha256"
if [ ! -f vendor/autoload.php ] || [ "$(cat "$LOCK_MARKER" 2>/dev/null)" != "$LOCK_SHA" ]; then
    note "installing composer dependencies (first run or composer.lock changed — a few minutes)..."
    if composer install --no-interaction --prefer-dist --no-progress; then
        echo "$LOCK_SHA" > "$LOCK_MARKER" 2>/dev/null || true
        # Regenerate the package-discovery manifest deterministically (composer's
        # post-autoload-dump hook can race the vendor write on some setups).
        php artisan package:discover >/dev/null 2>&1 || true
    else
        boot_failed "composer install failed — every page will error until it succeeds."
    fi
fi

# ------------------------------------------------------------- APP_KEY
if ! grep -q '^APP_KEY=base64' .env 2>/dev/null; then
    note "generating APP_KEY..."
    php artisan key:generate --force \
        || boot_failed "key:generate failed — pages will show 'No application encryption key'."
fi

# ------------------------------------------------------ wait for postgres
DB_HOST_WAIT="${DB_HOST:-postgres}"
DB_PORT_WAIT="${DB_PORT:-5432}"
note "waiting for PostgreSQL at ${DB_HOST_WAIT}:${DB_PORT_WAIT}..."
tries=0
while [ "$tries" -lt 30 ]; do
    if php -r '
        try {
            new PDO(
                sprintf("pgsql:host=%s;port=%s;dbname=%s", getenv("DB_HOST") ?: "postgres", getenv("DB_PORT") ?: "5432", getenv("DB_DATABASE") ?: "mudaraba"),
                getenv("DB_USERNAME") ?: "mudaraba",
                getenv("DB_PASSWORD") ?: "secret"
            );
        } catch (Throwable $e) {
            exit(1);
        }
    ' 2>/dev/null; then
        break
    fi
    tries=$((tries + 1))
    sleep 2
done
if [ "$tries" -ge 30 ]; then
    boot_failed "PostgreSQL not reachable after 30 tries. Check: docker compose logs postgres"
else
    note "PostgreSQL is up."
fi

# --------------------------------------------- storage dirs + permissions
mkdir -p storage/app/public \
         storage/framework/cache/data \
         storage/framework/sessions \
         storage/framework/views \
         storage/framework/testing \
         storage/logs \
         bootstrap/cache
# chown can fail on Windows bind mounts (Docker Desktop) — perms are 0777
# there anyway, so treat it as best-effort.
chmod -R ug+rwX storage bootstrap/cache 2>/dev/null || true
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true

# --------------------------------------------------------- storage:link
php artisan storage:link >/dev/null 2>&1 || true

# ------------------------------------------------------------- migrate
# A migration failure used to exit here (set -e) and crash-loop the app
# container — the 502 root cause. Now: log, keep php-fpm alive, retry later.
if php artisan migrate --force; then
    note "migrations applied."
else
    boot_failed "php artisan migrate FAILED — the app starts anyway; fix the error above, then re-run: docker compose exec app php artisan migrate --force"
fi

# ---------------------------------------------------------------- seed
# Seeds once (marker file). Default seeder = CleanStartSeeder (empty state,
# login + menus ready). For the canonical "July, 2026 For Sajid" demo data:
#   docker compose exec app php artisan db:seed --class=July2026Seeder --force
#   (or: make seed-demo)
if [ ! -f storage/app/.seeded ]; then
    note "seeding database (first run — CleanStartSeeder: empty state)..."
    if php artisan db:seed --force; then
        touch storage/app/.seeded
    else
        boot_failed "db:seed failed (marker not written, will retry next boot)."
    fi
fi

if [ "$BOOT_ERRORS" -gt 0 ]; then
    warn "boot completed with $BOOT_ERRORS bootstrap error(s) — php-fpm is starting, but the app is DEGRADED until they are fixed."
    warn "inspect: docker compose logs app"
else
    note "ready — login E0001 / Mudaraba@2026 (see README for the app URL)."
fi

exec "$@"
