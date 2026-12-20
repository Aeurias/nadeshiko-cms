# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2
#
# Nadeshiko's CMS application image (development, v1).
#
# Base: php:8.6-cli with the PHP built-in web server. The built-in
# server plus the Slim front controller as router keeps v1 local
# development simple. Use PHP-FPM behind a real web server later.
#
# Dependencies are installed in full, including dev dependencies.
# PHPStan and PHPUnit must run inside this image for the proofs.
# Do not use this image as a production image without revisiting
# that choice.
#
# Build context: the repository root. The build copies api/ to
# /app, then overlays templates/ and public/assets/ so the image
# also works without bind mounts.

FROM php:8.6-cli

# git and unzip let Composer fetch and unpack distributions.
# libgmp-dev supports ext-gmp. libonig-dev supports ext-mbstring.
# libxml2-dev supports ext-soap. No pcov PECL release supports
# PHP 8.6 yet: 1.0.12 fails to compile because INI_BOOL, INI_INT
# and INI_STR were removed from the 8.6 headers, and the 8.6 base
# image ships no pecl. Pin the unreleased upstream fix commit
# instead, with a SHA-256 check on the tarball.
RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        libgmp-dev \
        libonig-dev \
        libxml2-dev \
        unzip \
    && docker-php-ext-install gmp mbstring soap pdo_mysql \
    && mkdir -p /usr/src/php/ext/pcov \
    && curl -fsSL https://github.com/krakjoe/pcov/archive/9e4f26711c0ef1b1d745e7eedc4261b07bca9d1e.tar.gz -o /tmp/pcov.tar.gz \
    && echo "9db7a975240571d75fa676dab02874f4c23074f2677aa4b543a13a82cd2f0d3d  /tmp/pcov.tar.gz" | sha256sum -c - \
    && tar -xz --strip-components=1 -C /usr/src/php/ext/pcov -f /tmp/pcov.tar.gz \
    && rm /tmp/pcov.tar.gz \
    && docker-php-ext-install pcov \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY api/ /app/

RUN composer install --no-interaction --prefer-dist

COPY templates/ /app/templates/
COPY public/assets/ /app/public/assets/

EXPOSE 8080

CMD php -S 0.0.0.0:8080 -t public public/index.php
