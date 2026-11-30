#!/bin/sh
set -e

# Derive a stable APP_KEY from a host-generated secret, so it survives restarts
# without anyone having to paste a key by hand.
if [ -z "$APP_KEY" ] && [ -n "$APP_SECRET" ]; then
    APP_KEY="base64:$(php -r 'echo base64_encode(hash("sha256", getenv("APP_SECRET"), true));')"
    export APP_KEY
fi

php artisan package:discover --ansi
php artisan migrate --force
php artisan db:seed --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

# Generations are submitted and polled on the queue, so a worker must always be
# running. It restarts hourly to release memory, and immediately if it ever exits.
(
    while true; do
        php artisan queue:work --sleep=1 --max-time=3600 || true
        sleep 1
    done
) &

exec frankenphp php-server --root public/ --listen ":${PORT:-10000}"
