# syntax=docker/dockerfile:1

FROM php:8.4.29-fpm AS base
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/install-php-extensions
# sockets + iputils-ping: ping monitors send ICMP through an unprivileged socket, or the ping program as a fallback.
RUN install-php-extensions pdo_pgsql redis intl bcmath pcntl zip opcache sockets \
    && apt-get update && apt-get install -y --no-install-recommends curl unzip iputils-ping \
    && rm -rf /var/lib/apt/lists/*
COPY deploy/php/php.ini /usr/local/etc/php/conf.d/zz-kule.ini
COPY deploy/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-kule.conf

# Pure PHP: runs on the build machine's own architecture, so an arm64 image build does not
# emulate composer. The runtime stage has the extensions the platform check would look for.
FROM --platform=$BUILDPLATFORM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# A GitHub token avoids anonymous rate limits when composer downloads dists (optional build secret).
RUN --mount=type=secret,id=composer_auth \
    if [ -s /run/secrets/composer_auth ]; then export COMPOSER_AUTH="$(cat /run/secrets/composer_auth)"; fi; \
    composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --ignore-platform-reqs

FROM base AS runtime
WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app ./
COPY deploy/php/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
ENTRYPOINT ["entrypoint"]
CMD ["php-fpm"]
