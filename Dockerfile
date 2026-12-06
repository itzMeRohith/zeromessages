FROM php:8.4-apache-bookworm AS base

RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip procps libicu-dev libonig-dev libzip-dev libpq-dev libsqlite3-dev supervisor util-linux \
    && docker-php-ext-install -j"$(nproc)" bcmath intl mbstring pcntl pdo_mysql pdo_pgsql pdo_sqlite zip opcache \
    && pecl install redis && docker-php-ext-enable redis \
    && a2enmod rewrite headers setenvif \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html

FROM base AS build
COPY --from=node:22-bookworm-slim /usr/local/ /usr/local/
COPY . .
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader \
    && npm ci && npm run build \
    && rm -f bootstrap/cache/config.php \
    && find storage -type f -delete

FROM base AS runtime
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr
COPY --from=build /var/www/html /var/www/html
COPY caprover.apache.conf /etc/apache2/sites-available/000-default.conf
COPY caprover.supervisor.conf /etc/supervisor/supervisord.conf
COPY caprover-entrypoint.sh /usr/local/bin/caprover-entrypoint
RUN chmod +x /usr/local/bin/caprover-entrypoint \
    && chown -R www-data:www-data storage bootstrap/cache
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/up") === false ? 1 : 0);'
ENTRYPOINT ["caprover-entrypoint"]
CMD ["supervisord", "-c", "/etc/supervisor/supervisord.conf"]
