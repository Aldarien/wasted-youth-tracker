# syntax=docker/dockerfile:1

# ---- PHP dependencies (production only) ----
FROM composer:2 AS vendor
WORKDIR /build
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts \
    --ignore-platform-reqs
COPY src ./src
COPY bootstrap ./bootstrap
RUN composer dump-autoload --no-dev --optimize --no-interaction

# ---- Static assets ----
FROM node:22-alpine AS assets
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci
COPY scripts ./scripts
COPY resources ./resources
COPY public ./public
RUN npm run build:assets

# ---- Shared PHP base ----
FROM php:8.4-fpm AS base
RUN apt-get update && apt-get install -y --no-install-recommends \
    libonig-dev \
    && docker-php-ext-install -j$(nproc) pdo_mysql mbstring \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app

# ---- Development: application code comes from the .:/app mount ----
FROM base AS dev

# ---- Production (default, last stage) ----
FROM base AS production
COPY docker/php-fpm-prod.conf /usr/local/etc/php-fpm.d/zz-wyt.conf
COPY --from=vendor /build/vendor ./vendor
COPY composer.json composer.lock ./
COPY src ./src
COPY bootstrap ./bootstrap
COPY bin ./bin
COPY public ./public
COPY resources/views ./resources/views
COPY --from=assets /build/public/assets ./public/assets
# Numeric UID/GID so Kubernetes runAsNonRoot can verify it. Nothing in /app is writable.
RUN groupadd --gid 10001 wyt && useradd --uid 10001 --gid 10001 --no-create-home --shell /usr/sbin/nologin wyt
# Empty mount point for the static-asset volume: a new named volume inherits this ownership,
# so the unprivileged user can fill it (see deploy/quadlet/wyt-assets.container).
RUN mkdir -p /srv/public && chown 10001:10001 /srv/public
# Runtime defaults: logs as JSON on stderr, sessions in the database (any replica serves any request).
# Nothing under /app is written; file logs and the Twig cache go to /tmp/wyt (mount a tmpfs there).
ENV LOG_STDERR=true SESSION_DRIVER=database
USER 10001:10001
EXPOSE 9000
CMD ["php-fpm"]
