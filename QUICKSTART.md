# Mudaraba — Docker Quick Start & Troubleshooting

The full stack lives in [`docker-compose.yml`](./docker-compose.yml):

| Service | Image | Purpose |
|---|---|---|
| `postgres` | postgres:16-alpine | PostgreSQL 16, database `mudaraba` (user `mudaraba` / `secret`) |
| `app` | built from `docker/php/Dockerfile` | PHP 8.4-FPM + composer + required extensions |
| `nginx` | nginx:1.27-alpine | Serves `public/` and proxies PHP-FPM |
| `node` *(optional)* | built from `docker/node.Dockerfile` | Vite dev server with HMR on :5173 |

## Daily commands

```bash
docker compose up -d --build     # start (first boot builds the PHP image)
docker compose ps                # status
docker compose logs -f app       # follow app logs
make stop / make down / make reset
```

`make` targets: `start stop down reset rebuild dev migrate fresh seed-demo
seed-clean test pint stan build logs shell shell-db`.

## First boot — what happens automatically

The `app` entrypoint (`docker/php/entrypoint.sh`) runs on every start, all
steps idempotent:

1. Creates `.env` from `.env.example` (only if missing)
2. `composer install` (only if `vendor/` is missing — first run, a few minutes)
3. Generates `APP_KEY` (only if empty)
4. Waits until PostgreSQL accepts connections (up to 60s)
5. Creates/repairs `storage/` directories and `public/storage` symlink
6. `php artisan migrate --force`
7. Seeds **once** (marker file `storage/app/.seeded`): `DatabaseSeeder` →
   **CleanStartSeeder** — superadmin login, 16 sectors, 158 investors, menus +
   permissions, **zero balances** (blank canvas for the workflow)
8. Starts PHP-FPM

## Load the canonical demo data (recommended first)

After the stack is up:

```bash
make seed-demo      # July 2026 "For Sajid" reference data (150 investors, 16 sectors)
# or:  docker compose exec app php artisan db:seed --class=July2026Seeder --force
```

Then open http://localhost:8080, login `E0001 / Mudaraba@2026`, and check the
dashboard KPIs, Investor Profit grid and the Excel export.

## Troubleshooting

**Port 8080 already in use** — set a different host port before starting:

```bash
APP_PORT=8081 docker compose up -d --build
```

(Use `http://localhost:8081` as the app URL afterwards.)

**Port 5432 already in use** — the DB port is not published by default.
To reach PostgreSQL from a host GUI (pgAdmin/DBeaver), uncomment the
`ports` block under `postgres` in `docker-compose.yml` and set
`FORWARD_DB_PORT` to a free port, e.g.:

```bash
FORWARD_DB_PORT=5433 docker compose up -d
```

**`docker compose up` stuck on composer install** — first run downloads
~40 packages; watch progress with `docker compose logs -f app`.

**APP_KEY error / "No application encryption key"** — the key is generated
into `.env` on first boot. If `.env` was created by hand without one:

```bash
docker compose exec app php artisan key:generate --force
docker compose restart app
```

**502 Bad Gateway** — nginx is up, but the `app` (PHP-FPM) container is down
or crash-looping, so nginx has no upstream. Find the real error:

```bash
docker compose ps          # app should be "Up"; "Restarting" = crash loop
docker compose logs app    # the failing step prints an "[mudaraba] !!!" banner
```

Since 2027-01-02 the entrypoint is best-effort: a failed composer install,
migration or seed never kills the container — php-fpm still starts, so the
site shows Laravel's real error page (and `docker compose logs app` names
the step) instead of an opaque 502. If the app container is still
restarting, `docker compose logs app` shows exactly which step fails — fix
that, then `docker compose up -d --build`. Remember the entrypoint is
baked into the image (`docker/php/entrypoint.sh`), so changing it requires
a rebuild (`--build`), not just a restart.

**Lost business data / empty investors list** — the first-run auto-seed
could TRUNCATE a populated database when `storage/app/.seeded` was missing
(e.g. a fresh clone paired with an existing Docker volume). That path is
guarded now (see `DatabaseSeeder`), but if your data was already wiped,
restore the December 2026 master data (163 investors, 16 sectors, 161
investment + 15 sector transactions, BDT 165,483,500 reconciled):

```bash
docker compose exec app php artisan mudaraba:restore-business-data --december --dry-run   # inspect first
docker compose exec app php artisan mudaraba:restore-business-data --december              # restore
```

It takes its own safety backup first, never overwrites existing rows,
repairs the `E0001` login and the sidebar menus, and prints a before/after
table report. For login problems alone, `php artisan
mudaraba:ensure-superadmin --activate` is enough (never touches business
data).

**Postgres not reachable after 30 tries** — `docker compose logs postgres`;
if the healthcheck fails repeatedly, `make reset` wipes the DB volume and
starts over.

**Assets 404 after stopping the Vite dev server** — delete the hot-file
marker Laravel switches to while `node` runs:

```bash
rm -f public/hot
```

**Started node (HMR) and now CSS/JS is missing** — the Vite server must be
reachable at http://localhost:5173 (it is mapped by the `dev` profile).
Stop it and delete `public/hot` if you don't want HMR.

**Fresh start with demo data from scratch**:

```bash
make reset          # wipes DB volume + seed marker, restarts
make seed-demo
```

**Update after pulling new code**:

```bash
bash refresh.sh     # git pull + rebuild + migrate
```

**Windows (Docker Desktop)** — everything works on the WSL2 bind mount;
file-ownership `chown` steps in the entrypoint are best-effort and skipped
if the mount doesn't support them (permissions are 0777 there anyway).
