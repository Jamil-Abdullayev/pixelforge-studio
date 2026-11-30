# Production image: one container that serves the app and runs the queue worker.
# Built for hosts that give you a single process, such as Render's free tier.

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader --ignore-platform-reqs

FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
# The Ziggy Vue plugin is imported from the Composer package.
COPY --from=vendor /app/vendor/tightenco/ziggy ./vendor/tightenco/ziggy
ARG VITE_APP_NAME="Pixelforge Studio"
ENV VITE_APP_NAME=$VITE_APP_NAME
RUN npm run build

FROM dunglas/frankenphp:1-php8.4
RUN install-php-extensions pdo_pgsql pcntl opcache intl

# The binary ships with a capability for binding to ports below 1024. Hosts that
# forbid privilege escalation refuse to run it, and we listen on a high port anyway.
RUN setcap -r /usr/local/bin/frankenphp
WORKDIR /app
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
RUN chmod +x docker/start.sh && chown -R www-data:www-data storage bootstrap/cache

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    PORT=10000
EXPOSE 10000
CMD ["docker/start.sh"]
