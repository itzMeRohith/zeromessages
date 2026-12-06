#!/bin/sh
set -eu
umask 077

cd /var/www/html
: "${APP_KEY:?A permanent APP_KEY must be configured; it is never generated at startup}"

# Discard image-local caches and readiness before reading effective runtime configuration.
rm -f bootstrap/cache/config.php /tmp/zeromsg-ready.json
php artisan zeromsg:deployment mount --no-interaction

mkdir -p storage/app/public storage/app/private storage/framework/cache/data \
    storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
# Do not traverse symlinks or nested filesystems when repairing restored storage permissions.
find -P storage -xdev \( -type d -o -type f \) -exec chown www-data:www-data -- {} +
find -P storage -xdev -type d -exec chmod u+rwx -- {} +
find -P storage -xdev -type f -exec chmod u+rw -- {} +
chown www-data:www-data bootstrap/cache

# These checks, backups and migrations run as the actual application user.
runuser -u www-data -- php artisan zeromsg:deployment start --no-interaction
php artisan storage:link --force --no-interaction
runuser -u www-data -- php artisan config:cache --no-interaction
runuser -u www-data -- php artisan view:cache --no-interaction
runuser -u www-data -- php artisan zeromsg:deployment ready --no-interaction

exec "$@"
