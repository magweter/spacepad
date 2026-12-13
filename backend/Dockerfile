FROM composer:lts AS php_builder

WORKDIR /app

# Copy dependency manifests first — composer install is cached until lock file changes
COPY composer.json composer.lock ./
RUN composer install --no-cache --no-dev --no-scripts --no-autoloader --ansi --no-interaction --ignore-platform-reqs
# --no-scripts skips pre-autoload-dump, so strip the unused Google API services explicitly
RUN composer run-script pre-autoload-dump --ansi --no-interaction

# Only the PSR-4 autoload paths are needed to generate the optimised classmap
# (composer.json defines: App\ => app/, Database\Factories\ => database/factories/, Database\Seeders\ => database/seeders/)
COPY app ./app
COPY database ./database

RUN composer dump-autoload -o --ignore-platform-reqs --no-scripts

# Node.js builder stage. The built assets are plain CSS and JS, the same on every platform, so
# this stage runs once on the builder's own platform instead of once per target. Under QEMU the
# arm64 pass crashed with "Illegal instruction" in pnpm install, and it was the slowest step.
FROM --platform=$BUILDPLATFORM node:22-alpine AS node_builder

WORKDIR /app

# Install pnpm
RUN corepack enable && corepack prepare pnpm@10.34.5 --activate

COPY package.json pnpm-lock.yaml ./
COPY vite.config.js ./
COPY resources ./resources

RUN pnpm install --frozen-lockfile && pnpm run build

# Base image with PHP extensions
FROM serversideup/php:8.4-fpm-nginx AS base

USER root
# Pull in Debian security fixes released since the upstream image was last built, so the
# weekly Trivy image scan does not depend on serversideup's rebuild schedule.
# APT_REFRESH is a cache key: CI sets it to the current date, so this layer is rebuilt
# daily instead of being replayed from the layer cache indefinitely.
ARG APT_REFRESH
RUN echo "apt refresh: ${APT_REFRESH}" \
    && apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && rm -rf /var/lib/apt/lists/*
RUN install-php-extensions opentelemetry protobuf
# The base image ships a full compiler toolchain (gcc, g++, make, binutils, libc6-dev,
# linux-libc-dev). Nothing needs it at runtime, and linux-libc-dev alone adds some fifty
# kernel CVEs to every weekly image scan. Drop it once the extensions above are built.
RUN apt-get purge -y --auto-remove gcc g++ make linux-libc-dev libc6-dev binutils cpp pkg-config \
    && rm -rf /var/lib/apt/lists/*

# CVE-2026-109618 / CVE-2026-109619 (php2shell) are fixed in PHP 8.4.27. The tag above floats,
# so fail the build rather than ship an older PHP from a stale registry mirror or layer cache.
RUN php -r 'exit(version_compare(PHP_VERSION, "8.4.27", "<") ? 1 : 0);' \
    || (echo "PHP $(php -r 'echo PHP_VERSION;') is older than 8.4.27" >&2 && exit 1)

# Hardening recommended in the php2shell advisory. Spacepad does not use upload progress
# tracking, and the largest upload it accepts is 4 MB (advertisement image), so the
# serversideup default of 100M is far more than any request needs. Self-hosters can still
# override the size limits with PHP_POST_MAX_SIZE / PHP_UPLOAD_MAX_FILE_SIZE.
RUN echo "session.upload_progress.enabled = Off" > /usr/local/etc/php/conf.d/spacepad-security.ini
ENV PHP_POST_MAX_SIZE=32M \
    PHP_UPLOAD_MAX_FILE_SIZE=8M

FROM base AS production

ARG GIT_TAG
ARG GIT_COMMIT

ENV SPACEPAD_VERSION=${GIT_TAG:-${GIT_COMMIT}}

# Copy only the files needed to run the application in production
# (excludes tests/, requests/, docs/, phpunit.xml, vite/tailwind configs, package.json, etc.)
COPY --chown=www-data:www-data artisan composer.json composer.lock /var/www/html/
COPY --chown=www-data:www-data app /var/www/html/app
COPY --chown=www-data:www-data bootstrap /var/www/html/bootstrap
COPY --chown=www-data:www-data config /var/www/html/config
COPY --chown=www-data:www-data database /var/www/html/database
COPY --chown=www-data:www-data lang /var/www/html/lang
COPY --chown=www-data:www-data public /var/www/html/public
COPY --chown=www-data:www-data resources /var/www/html/resources
COPY --chown=www-data:www-data routes /var/www/html/routes
COPY --chown=www-data:www-data storage /var/www/html/storage

# Bring in built artefacts from builder stages
COPY --chown=www-data:www-data --from=php_builder /app/vendor /var/www/html/vendor
COPY --chown=www-data:www-data --from=node_builder /app/public/build /var/www/html/public/build

USER www-data

RUN mkdir -p storage && touch storage/database.sqlite
