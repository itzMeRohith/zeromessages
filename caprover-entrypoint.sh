#!/bin/sh
set -eu

cd /var/www/html
: "${APP_KEY:?Set a permanent APP_KEY in CapRover before deploying}"

mkdir -p storage/app/public storage/app/private storage/framework/cache/data \
    storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
    export DB_DATABASE="${DB_DATABASE:-/var/www/html/storage/app/database.sqlite}"
    touch "$DB_DATABASE"
fi

chown -R www-data:www-data storage bootstrap/cache
php artisan storage:link --force

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force --no-interaction
fi

php artisan config:cache
php artisan view:cache
chown -R www-data:www-data storage bootstrap/cache

exec "$@"
