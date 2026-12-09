ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip rsync libzip-dev libicu-dev \
    && docker-php-ext-install pdo_mysql bcmath intl zip pcntl \
    && pecl install pcov \
    && docker-php-ext-enable pcov \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN { echo "memory_limit=-1"; echo "pcov.enabled=0"; echo "pcov.directory=/package/src"; } > /usr/local/etc/php/conf.d/zz-package.ini \
    && git config --system --add safe.directory '*'

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_HOME=/tmp/composer \
    COMPOSER_CACHE_DIR=/tmp/composer-cache \
    COMPOSER_NO_INTERACTION=1

WORKDIR /package
