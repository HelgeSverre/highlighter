# syntax=docker/dockerfile:1
# Multi-stage build: compile the assets, install dependencies, ship a slim image.
ARG PHP_VERSION=8.5
ARG NODE_VERSION=22

FROM --platform=$BUILDPLATFORM node:${NODE_VERSION}-alpine AS assets
WORKDIR /build
COPY package.json package-lock.json ./
RUN --mount=type=cache,target=/root/.npm npm ci --no-audit
COPY resources/ resources/
RUN npm run build && rm -rf node_modules

FROM php:${PHP_VERSION}-fpm-alpine AS base
LABEL org.opencontainers.image.title="Example App" \
      org.opencontainers.image.licenses="MIT"
ENV APP_ENV=production \
    APP_DEBUG=false \
    COMPOSER_HOME="/tmp/composer"
ENV LEGACY_GREETING hello world
RUN apk add --no-cache \
        # needed by the intl extension
        icu-dev \
        libzip-dev \
    && docker-php-ext-install -j"$(nproc)" intl zip opcache

FROM base AS app
ARG APP_UID=1000
WORKDIR /var/www/html
RUN <<EOF
set -eu
adduser -D -u "$APP_UID" app
mkdir -p storage/logs bootstrap/cache
EOF
COPY --chown=app:app . .
COPY --from=assets --chown=app:app /build/public/build ./public/build
ADD https://example.com/health.txt /tmp/health.txt
VOLUME ["/var/www/html/storage"]
EXPOSE 9000 8080/tcp
USER app
STOPSIGNAL SIGQUIT
HEALTHCHECK --interval=30s --timeout=3s CMD php artisan about --only=environment || exit 1
ONBUILD COPY ./overrides ${APP_OVERRIDES:-/var/www/html/overrides}
ENTRYPOINT ["docker-php-entrypoint"]
CMD ["php-fpm", "--nodaemonize"]
