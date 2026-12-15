#!/bin/sh
set -e
cd /var/www/html

if [ "$1" = "apache2-foreground" ]; then
    if [ -z "$APP_KEY" ]; then
        echo "APP_KEY is empty. Make one with:" >&2
        echo "  docker compose --env-file .env.production run --rm --no-deps app php artisan key:generate --show" >&2
        echo "and put it in .env.production." >&2
        exit 1
    fi

    mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/dompdf
    chown -R www-data:www-data storage bootstrap/cache

    if [ "$MIGRATE_ON_STARTUP" = "true" ] || [ "$MIGRATE_ON_STARTUP" = "1" ]; then
        echo "Creating / updating database tables..."
        php artisan migrate --force
    fi
    php artisan config:cache
    php artisan view:cache
    chown -R www-data:www-data storage bootstrap/cache
fi

exec "$@"
