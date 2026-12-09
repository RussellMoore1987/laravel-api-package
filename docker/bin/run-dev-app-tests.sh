#!/bin/sh
# Runs the end-to-end suite of the development app against the running "app" container.
set -e

cd /dev-app

if [ ! -f artisan ]; then
    echo "The dev app is not installed. Run: docker compose run --rm php composer dev:install" >&2
    exit 1
fi

rsync -a /dev-app-overlay/ /dev-app/

export DB_DATABASE="${DEV_DB_DATABASE:-core_api_dev}"
export E2E_BASE_URL="${E2E_BASE_URL:-http://app:8000}"

echo ">> Waiting for ${E2E_BASE_URL}/up"
i=0
until php -r 'exit(@file_get_contents(getenv("E2E_BASE_URL")."/up") === false ? 1 : 0);'; do
    i=$((i + 1))
    if [ "$i" -gt 40 ]; then
        echo "The dev app is not reachable. Start it with: docker compose up -d app" >&2
        exit 1
    fi
    sleep 2
done

php artisan migrate --force
php artisan test --testsuite=E2E
