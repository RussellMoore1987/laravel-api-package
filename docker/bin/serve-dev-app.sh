#!/bin/sh
# Serves the development Laravel application once it has been installed.
set -e

if [ ! -f /dev-app/artisan ]; then
    echo "Development app is not installed yet. Run: docker compose run --rm php composer dev:install" >&2
    echo "Waiting for installation..." >&2
    while [ ! -f /dev-app/artisan ] || [ ! -f /dev-app/vendor/autoload.php ]; do sleep 3; done
fi

cd /dev-app
exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload
