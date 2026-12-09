#!/bin/sh
# Creates (or refreshes) the development Laravel app in /dev-app and installs this package into it
# as an independent Composer dependency (path repository, symlinked to /package).
set -e

# The tooling container defaults to the testing database; the dev app uses its own.
export DB_DATABASE="${DEV_DB_DATABASE:-core_api_dev}"
export DB_USERNAME="${DB_USERNAME:-core_api}"
export DB_PASSWORD="${DB_PASSWORD:-secret}"

LARAVEL_CONSTRAINT="${DEV_APP_LARAVEL:-^13.0}"

if [ ! -f /dev-app/artisan ]; then
    echo ">> Creating Laravel ${LARAVEL_CONSTRAINT} skeleton"
    rm -rf /tmp/skeleton
    composer create-project "laravel/laravel:${LARAVEL_CONSTRAINT}" /tmp/skeleton --no-interaction --prefer-dist --no-scripts
    rsync -a /tmp/skeleton/ /dev-app/
    rm -rf /tmp/skeleton
fi

cd /dev-app

echo ">> Syncing overlay files"
rsync -a /dev-app-overlay/ /dev-app/

if [ ! -f .env ]; then
    cp .env.example .env
fi

# Point the app at the compose MySQL service
sed -i \
    -e 's#^DB_CONNECTION=.*#DB_CONNECTION=mysql#' \
    -e 's#^\# DB_HOST=.*#DB_HOST=mysql#' -e 's#^DB_HOST=.*#DB_HOST=mysql#' \
    -e 's#^\# DB_PORT=.*#DB_PORT=3306#' -e 's#^DB_PORT=.*#DB_PORT=3306#' \
    -e 's#^\# DB_DATABASE=.*#DB_DATABASE=core_api_dev#' -e 's#^DB_DATABASE=.*#DB_DATABASE=core_api_dev#' \
    -e 's#^\# DB_USERNAME=.*#DB_USERNAME=core_api#' -e 's#^DB_USERNAME=.*#DB_USERNAME=core_api#' \
    -e 's#^\# DB_PASSWORD=.*#DB_PASSWORD=secret#' -e 's#^DB_PASSWORD=.*#DB_PASSWORD=secret#' \
    -e 's#^SESSION_DRIVER=.*#SESSION_DRIVER=file#' \
    -e 's#^CACHE_STORE=.*#CACHE_STORE=file#' \
    -e 's#^QUEUE_CONNECTION=.*#QUEUE_CONNECTION=sync#' \
    .env

composer config repositories.core-api-package '{"type":"path","url":"/package","options":{"symlink":true}}'
composer config minimum-stability dev
composer config prefer-stable true
composer require "core-integration/laravel-api-package:*@dev" --no-interaction --no-progress -W

if ! grep -q "^APP_KEY=base64" .env; then
    php artisan key:generate --force
fi

if [ ! -f config/sanctum.php ]; then
    php artisan install:api --no-interaction || true
fi

php artisan migrate --force
php artisan db:seed --force --class=DevSeeder

echo ">> Dev app ready. Start it with: docker compose up -d app"
