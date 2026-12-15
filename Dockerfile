# EFLOW TPM Competency Matrix (Laravel) - production image
# Apache + PHP 8.3, listening on port 8000 like the Python version it replaces.

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts

FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        curl libldap2-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libicu-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql ldap zip gd intl opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/tpm.ini
RUN sed -i 's/^Listen 80$/Listen 8000/' /etc/apache2/ports.conf

WORKDIR /var/www/html
COPY --from=vendor /app /var/www/html
COPY docker/entrypoint.sh /usr/local/bin/tpm-entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/tpm-entrypoint \
    && chmod +x /usr/local/bin/tpm-entrypoint \
    && rm -f .env bootstrap/cache/*.php database/database.sqlite \
    && chown -R www-data:www-data storage bootstrap/cache

ENV APP_ENV=production \
    APP_DEBUG=false \
    MIGRATE_ON_STARTUP=true

EXPOSE 8000

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -fsS http://127.0.0.1:8000/healthz || exit 1

ENTRYPOINT ["tpm-entrypoint"]
CMD ["apache2-foreground"]
