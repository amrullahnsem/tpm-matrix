# EFLOW TPM Competency Matrix (Laravel)

Skill matrix, assessments, training exercises, one-point lessons and reports for plant maintenance teams.
This is the Laravel rebuild of the earlier Python system.

- `docs/REBUILD.md`: what was rebuilt, how to run it locally, and where it differs from the Python version.
- `docs/DEPLOY.md`: installing on the server, copying the data over and switching the live address.

## Run locally

    composer install
    cp .env.example .env
    php artisan key:generate
    php artisan migrate
    php artisan serve --port=8020
    php artisan test

Needs PHP 8.3 with `pdo_sqlite` (or `pdo_mysql`), `ldap`, `gd`, `zip`, `intl`.
