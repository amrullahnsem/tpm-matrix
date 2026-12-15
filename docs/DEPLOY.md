# Deploying the Laravel version and switching the live site

The Python version stays live until the last step of part C. Every step before that can be repeated or
abandoned without affecting users.

What the files do:

| File | Purpose |
|---|---|
| `Dockerfile`, `docker/` | Image with Apache + PHP 8.3, listening on port 8000 like the Python container |
| `docker-compose.yml` | The site plus its own MySQL 8 (database `tpm_laravel`) |
| `.env.production.example` | All settings for the live server; copy and fill in |
| `deploy/nginx.conf` | For a plain Linux server without Docker |

The Laravel system uses its **own database** (`tpm_laravel`). The Python database is only read, once per import,
and is never changed. That is what makes going back simple.

---

## A. Install with Docker (same way the Python version runs)

On the live server, in a new folder next to the Python one:

1. Copy the project folder to the server (without `vendor`, `node_modules`, `.env`).
2. `cp .env.production.example .env.production` and fill in:
   - `DB_PASSWORD`, `DB_ROOT_PASSWORD`: new passwords of your choice.
   - `LDAP_*`, `LOCAL_ADMIN_*`, `ADMIN_USERS`: the same values as in the Python system's `.env`.
   - `APP_PORT=8001` for now, so it runs beside the Python version (port 8000).
   - For the trial only: `APP_URL=http://<server>:8001` and `SESSION_SECURE_COOKIE=false`.
3. Build, then make the application key and put it in `APP_KEY`:

       docker compose --env-file .env.production build
       docker compose --env-file .env.production run --rm --no-deps app php artisan key:generate --show

4. Start it. The tables are created automatically on first start:

       docker compose --env-file .env.production up -d
       docker compose --env-file .env.production ps
       curl http://127.0.0.1:8001/healthz

## A2. Install on a plain server instead (no Docker)

Needs PHP 8.3 with the extensions `pdo_mysql ldap gd zip intl mbstring dom fileinfo`, Composer, MySQL 8 and a
web server whose document root is the `public` folder (`deploy/nginx.conf` for nginx + PHP-FPM; on Windows,
Laragon or IIS with the same document root).

    composer install --no-dev --optimize-autoloader
    cp .env.production.example .env          # fill in as in A.2, DB_HOST / DB_PORT of your MySQL
    php artisan key:generate
    php artisan migrate --force
    php artisan config:cache
    php artisan view:cache

The web server's user must be able to write to `storage` and `bootstrap/cache`. After every change to `.env`
run `php artisan config:cache` again.

---

## B. Copy the data and try it out

1. Back up the Python database first (it is only read, this is a precaution):

       docker exec eflow-tpm-mysql mysqldump -u root -p tpm_matrix > tpm_matrix_before_switch.sql

2. Fill in the `OLD_DB_*` lines in `.env.production` so the new system can read the Python MySQL
   (from inside Docker, `OLD_DB_HOST` is the server's own network address or `host.docker.internal`, port 3306),
   then restart and import:

       docker compose --env-file .env.production up -d
       docker compose --env-file .env.production exec app php artisan tpm:import --mysql --fresh

   If the Python system uses the SQLite file instead, copy `tpm_matrix.db` into the container and run
   `php artisan tpm:import /path/to/tpm_matrix.db --fresh`.

   The command lists every table with its number of rows. `--fresh` empties the Laravel tables first, so it can
   be repeated as often as needed.

3. Open `http://<server>:8001`, sign in and compare with the live site: Personnel list, one employee profile and
   spider chart, My Tasks, Plant Setup, one PDF and one Excel report. On IT / System, use "Test a sign-in" and
   the directory check.

---

## C. Switch the live address (about 10 minutes, pick a quiet time)

1. Tell users. Anything they enter in the Python version after step 3 will not be carried over.
2. In `.env.production` set:

       APP_URL=https://ims.humebm.com.my/tpm-matrix
       SESSION_SECURE_COOKIE=true
       APP_PORT=8000

3. Stop the Python site so no new data is entered (its database container keeps running):

       docker stop eflow-tpm-matrix

4. Import the final data and start the new site on port 8000:

       docker compose --env-file .env.production exec app php artisan tpm:import --mysql --fresh
       docker compose --env-file .env.production up -d

5. Check `https://ims.humebm.com.my/tpm-matrix/healthz`, then sign in and look at the same pages as in B.3.

The front proxy does not need to change: it keeps forwarding `/tpm-matrix/` to port 8000. The site answers
whether the proxy keeps the folder in the address or removes it. Everyone has to sign in once more, because
the two versions do not share sign-in cookies.

## D. Going back

Nothing in the Python system was changed, so going back is two commands:

    docker compose --env-file .env.production stop app
    docker start eflow-tpm-matrix

Data entered in the Laravel version after the switch stays in `tpm_laravel` and is **not** copied back to
Python. Decide within the first day or two whether to stay.

## E. After the switch

- Backup: `docker exec eflow-tpm-laravel-mysql mysqldump -u root -p tpm_laravel > backup.sql` (schedule it daily).
- Logs: `docker logs eflow-tpm-laravel`, and `storage/logs` inside the `tpm_storage` volume.
- Updating: copy the new code, then `docker compose --env-file .env.production up -d --build`.
  New tables are created on start (`MIGRATE_ON_STARTUP=true`).
- Remove the `OLD_DB_*` values from `.env.production` once the import is final.
- Keep the Python containers stopped (not removed) for a few weeks, then remove them and their volumes.
