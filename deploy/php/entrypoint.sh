#!/bin/sh
set -e

# Warm the framework caches on every container start; they depend on the runtime env.
if [ "${APP_ENV:-production}" = "production" ]; then
    php artisan config:cache
    php artisan route:cache
    php artisan event:cache
    php artisan view:cache
fi

exec "$@"
