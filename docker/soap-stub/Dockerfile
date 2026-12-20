# Copyright (c) 2026 Nadeshiko
# Licensed under the EUPL.
# SPDX-License-Identifier: EUPL-1.2

FROM php:8.6-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libxml2-dev \
    && docker-php-ext-install soap \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY server.php /app/server.php
RUN mkdir -p /var/log/soap-stub

EXPOSE 7878
CMD ["php", "-S", "0.0.0.0:7878", "/app/server.php"]
